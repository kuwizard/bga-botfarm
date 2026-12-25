#!/bin/bash
# Makes an Ubuntu computer (22.04+, x86_64 or aarch64; WSL 2 or not) a Botfarm client: PHP 8.4 or later,
# MySQL 8.4.4 (Studio's version), the agent, its enrollment, and a systemd user service that runs without a
# login (PLAN.md §9.2). Needs sudo, and Tailscale before it (doc/NETWORK.md). The Mac's `farm enroll-token`
# prints the command:
#
#   curl -fsSL 'http://<mac>:8787/install.sh?token=<enroll token>' | bash
#   curl -fsSL 'http://<mac>:8787/install.sh?token=<enroll token>' | bash -s -- --name attic --location "Attic"
#
# Safe to run again: whatever is already there is kept, and the same link works until its token expires.
#
# The server fills in the next four lines (Botfarm\Server\Api\InstallApi).
SERVER='@SERVER@'
TOKEN='@TOKEN@'
VERSION='@VERSION@'
SHA256='@SHA256@'

set -euo pipefail

MYSQL_VERSION=8.4.4
MYSQL="$HOME/.botfarm/mysql"
AGENT="$HOME/.botfarm/agent"
UNIT=botfarm-agent.service
SYS="${BOTFARM_INSTALL_SYSROOT:-}" # the tests' own /etc, /proc and /run
# The caller's locale (en_GB.UTF-8 through ssh from a Mac) is often not installed here; C.UTF-8 always is
export LC_ALL=C.UTF-8
# The service runs with the default home, so the installer must not follow another one
unset BOTFARM_AGENT_HOME

say() { printf '\n== %s\n' "$*"; }
die() { printf 'install.sh: %s\n' "$*" >&2; exit 1; }
# sudo drops the environment, so the no-questions settings go on each apt-get line
apt_get() { sudo DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a LC_ALL=C.UTF-8 apt-get "$@"; }
is_wsl() { grep -qi microsoft "$SYS/proc/version" 2>/dev/null; }
# Under `curl | bash` stdin is this script, so a question is asked on the terminal itself
has_terminal() { { : >/dev/tty; } 2>/dev/null; }
valid_name() { [[ "$1" =~ ^[a-z0-9][a-z0-9-]*$ ]]; }

check_computer() {
    [ "$(id -u)" -ne 0 ] || die 'run it as your own user, not as root: the agent and MySQL run as that user'
    case "$(uname -m)" in
        x86_64|aarch64) ;;
        *) die "no MySQL build for $(uname -m)" ;;
    esac
    command -v apt-get >/dev/null || die 'only Ubuntu is supported (no apt-get here)'
}

choose_name() {
    [ ! -f "$AGENT/agent.json" ] || return 0 # enrolled already: it has one
    if [ -z "$NAME" ]; then
        NAME=$(hostname | tr '[:upper:]' '[:lower:]' | sed -e 's/\..*//' -e 's/[^a-z0-9-]/-/g' -e 's/^-*//')
        if has_terminal; then
            local answer
            while :; do
                printf "This computer's name in the farm (a-z, 0-9, -) [%s]: " "$NAME" >/dev/tty
                read -r answer </dev/tty || answer=
                answer=${answer:-$NAME}
                valid_name "$answer" && break
            done
            NAME=$answer
            if [ -z "$LOCATION" ]; then
                printf 'Where it is (may be empty): ' >/dev/tty
                read -r LOCATION </dev/tty || LOCATION=
            fi
        fi
    fi
    valid_name "$NAME" || die "a client's name is made of a-z, 0-9 and -, got '$NAME': pass one with --name"
}

ask_sudo() {
    sudo -n true 2>/dev/null && return
    has_terminal || die 'sudo wants a password, and there is no terminal to ask on: run it in one (`ssh -t`)'
    echo 'sudo is needed for the packages and for the service to run without a login'
    sudo -v
}

need_systemd() {
    [ ! -d "$SYS/run/systemd/system" ] || return 0
    is_wsl || die 'systemd does not run here, and the agent is a systemd service'
    local conf="$SYS/etc/wsl.conf"
    if grep -Eqs '^[[:space:]]*systemd[[:space:]]*=' "$conf"; then
        sudo sed -i.botfarm-old -E 's/^[[:space:]]*systemd[[:space:]]*=.*/systemd=true/' "$conf"
    elif grep -Eqs '^[[:space:]]*\[boot\]' "$conf"; then
        sudo sed -i.botfarm-old -E 's/^[[:space:]]*\[boot\].*/&\
systemd=true/' "$conf"
    else
        printf '\n[boot]\nsystemd=true\n' | sudo tee -a "$conf" >/dev/null
    fi
    die 'systemd was off in this distro. It is on now in /etc/wsl.conf: run `wsl --shutdown` in PowerShell, open the distro again, and run the same command once more'
}

# PHP 8.4 comes from packages.sury.org, or Ubuntu's own when that is 8.4 or later (26.04 ships 8.5).
# ppa:ondrej/php, the same maintainer's older place, is frozen and sends people there. It also changed its
# label, and `apt-get update` fails on a computer that has it until someone accepts that: so it goes away.
# The packages installed from it stay, and get their updates from the new place.
sury_configured() { grep -rqs 'packages\.sury\.org/php' "$SYS/etc/apt/sources.list.d/"; }
# From either place, also when an earlier run was cut off between the two (`+deb.sury.org+1`, `+debsuryorg24.04`)
sury_installed() { dpkg-query -W -f '${Version}' php8.4-cli 2>/dev/null | grep 'sury' >/dev/null; }
distro_php() { apt-cache policy php | awk '/Candidate:/{sub(/^[0-9]+:/, "", $2); split($2, v, /[.+]/); print v[1] * 100 + v[2]}'; }
install_packages() {
    say Packages
    local file codename tmp php libaio
    while IFS= read -r file; do
        [ -n "$file" ] || continue
        echo "Removing the frozen ppa:ondrej/php ($file)"
        sudo rm -f "$file"
    done <<<"$(grep -rls 'ondrej/php' "$SYS/etc/apt/sources.list.d/" || true)"
    apt_get update -qq
    # procps: the agent looks at processes with ps and pgrep
    apt_get install -y -qq curl ca-certificates xz-utils git procps >/dev/null
    # With sury's place or packages here, the version of `php` says nothing about Ubuntu's own
    if ! sury_configured && ! sury_installed && [ "$(distro_php)" -ge 804 ] 2>/dev/null; then
        php=php
    else
        php=php8.4
        if ! sury_configured; then
            codename=$(. "$SYS/etc/os-release" && echo "${VERSION_CODENAME:-}")
            curl -fsSL -o /dev/null "https://packages.sury.org/php/dists/$codename/Release" ||
                die "no PHP 8.4 for this system ('$codename'), not even from packages.sury.org"
            # What https://packages.sury.org/php/README.txt does
            tmp=$(mktemp -d)
            curl -fsSL -o "$tmp/keyring.deb" https://packages.sury.org/debsuryorg-archive-keyring.deb
            sudo dpkg -i "$tmp/keyring.deb" >/dev/null
            rm -rf "$tmp"
            printf '%s\n' 'Types: deb' 'URIs: https://packages.sury.org/php/' "Suites: $codename" 'Components: main' \
                'Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg' |
                sudo tee "$SYS/etc/apt/sources.list.d/php.sources" >/dev/null
            apt_get update -qq
        fi
    fi
    # libaio1t64 from Ubuntu 24.04 on, libaio1 before. libncurses6 for the mysql client: a server install may lack it
    libaio=libaio1t64
    apt-cache show libaio1t64 >/dev/null 2>&1 || libaio=libaio1
    # pcntl and posix are built into Ubuntu's cli
    apt_get install -y -qq "$php-cli" "$php-curl" "$php-mysql" "$php-mbstring" "$php-xml" "$php-pcov" "$libaio" libnuma1 libncurses6 >/dev/null
    php -r '
        if (PHP_VERSION_ID < 80400) { fwrite(STDERR, "`php` is " . PHP_VERSION . ", 8.4 or later is needed\n"); exit(1); }
        foreach (["curl", "mysqli", "mbstring", "dom", "pcntl", "posix"] as $e) if (!extension_loaded($e)) { fwrite(STDERR, "PHP " . PHP_VERSION . " lacks $e\n"); exit(1); }
        echo "PHP ", PHP_VERSION, "\n";
    ' || die "another PHP comes first here. Choose the one just installed: sudo update-alternatives --config php"
}

# Its name on the tailnet is what the dashboard's `ssh` command uses, so it must be the farm's
name_on_tailnet() {
    [ -n "$NAME" ] && command -v tailscale >/dev/null || return 0
    sudo tailscale set --hostname="$NAME" ||
        echo "Could not name this computer '$NAME' on the tailnet: the dashboard's ssh command won't work" >&2
}

# A user service without a login needs lingering. This is also what starts the user's systemd, which a plain
# `wsl` shell may not have
user_systemd() {
    say 'systemd for this user'
    sudo loginctl enable-linger "$(id -un)"
    export XDG_RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"
    local i
    for ((i = 0; i < 20; i++)); do
        systemctl --user show-environment >/dev/null 2>&1 && return
        sleep 0.5
    done
    die "the user's systemd does not answer (\`systemctl --user status\`). On WSL: run \`wsl --shutdown\` in PowerShell, open the distro again, and run the same command once more"
}

# At a shutdown systemd stops tailscaled and this user's services at the same moment, so the agent's goodbye
# raced the tunnel it goes through, and the server took a restart for a lost client (`lenovo`, 2026-12-24).
# Things stop in the reverse of the order they start in: this user's systemd now starts after tailscaled. (The
# rest of the network waited already, through systemd-user-sessions.service.) A user unit can't say this
# itself: it can't name a system unit.
# Ubuntu also kills a user's services 5 s into a shutdown (user@.service.d/timeout.conf), and the goodbye can
# take 9 s: 3 for the workers to end, 3 for the last results, 3 for itself. Drop-ins of all directories are read
# by name, and the last one wins: `zz-`, or Ubuntu's timeout.conf would overrule this one.
# tailscaled in its turn has to stop before the Wi-Fi (wpa_supplicant, which is before network.target). It only
# asks to stop before NetworkManager, and without its network it hung for 36 s (`lenovo`, 2026-12-24).
goodbye_before_network() {
    local dir
    dir="$SYS/etc/systemd/system/user@$(id -u).service.d"
    sudo mkdir -p "$dir"
    printf '%s\n' '# Botfarm: the agent says goodbye before the network goes (its install.sh)' \
        '[Unit]' 'After=tailscaled.service' '[Service]' 'TimeoutStopSec=20' | sudo tee "$dir/zz-botfarm.conf" >/dev/null
    dir="$SYS/etc/systemd/system/tailscaled.service.d"
    sudo mkdir -p "$dir"
    printf '%s\n' '# Botfarm: tailscaled stops before the Wi-Fi, or it hangs at a shutdown (its install.sh)' \
        '[Unit]' 'After=network.target' | sudo tee "$dir/botfarm.conf" >/dev/null
    sudo systemctl daemon-reload
}

# Off until a time (PLAN.md §9.3, H6): the agent may run this one script as root, and the script checks what it
# is given. Only for a real computer with a clock that can start it: not WSL, not a rented server.
allow_power_off() {
    local file="$SYS/usr/local/sbin/botfarm-power" rule="$SYS/etc/sudoers.d/botfarm-power"
    ! is_wsl && [ "$(systemd-detect-virt 2>/dev/null)" = none ] && [ -e "$SYS/sys/class/rtc/rtc0/wakealarm" ] || return 0
    say 'Off until a time'
    sudo mkdir -p "${file%/*}"
    # Under another name until it is whole, as root runs it
    sudo tee "$file.new" >/dev/null <<'POWER'
#!/bin/bash
# Botfarm: switches this computer off, or puts it to sleep, until a time. Written by the agent's install.sh,
# and run by the agent as root through /etc/sudoers.d/botfarm-power.
#
#   botfarm-power check            can it?
#   botfarm-power set <time>       sets the clock and reads it back
#   botfarm-power off|sleep <time> sets the clock and goes; `sleep` returns when it is awake again
#
# <time> is in seconds since 1970. It prints `ok`, or why not, and always exits 0.
PATH=/usr/sbin:/usr/bin:/sbin:/bin
export LC_ALL=C
RTC=/sys/class/rtc/rtc0
no() { echo "$*"; exit 0; }
apart() { local d=$(($1 - $2)); echo "${d#-}"; }

check() {
    [ -e "$RTC/wakealarm" ] && [ -e "$RTC/since_epoch" ] || no 'this computer has no clock that can start it'
    command -v rtcwake >/dev/null || no 'rtcwake is missing (package util-linux-extra)'
    local now up set
    now=$(date +%s)
    [ "$(apart "$(cat "$RTC/since_epoch")" "$now")" -le 120 ] || no 'its built-in clock is wrong: `sudo hwclock --systohc` sets it'
    # What the clock said at the last start. One that was reset (a dead battery, the computer taken apart) says
    # 2015 or so; the network has corrected it since, but it may lose the next start time just the same
    set=$(journalctl -k -b 0 -o cat --no-pager 2>/dev/null | sed -n 's/.*setting system clock to .*(\([0-9]*\)).*/\1/p' | head -n 1)
    read -r up _ </proc/uptime
    [ -z "$set" ] || { [ "$set" -gt 1797000000 ] && [ "$(apart "$set" $((now - ${up%.*})))" -le 600 ]; } ||
        no 'its built-in clock was wrong at the last start, so it may not keep a start time: check it, and restart the computer'
}

arm() {
    [[ "$1" =~ ^[0-9]{10}$ ]] || no 'a time is needed, in seconds since 1970'
    local in=$(($1 - $(date +%s))) out
    [ "$in" -ge 120 ] && [ "$in" -le 2592000 ] || no 'the time must be 2 minutes to 30 days from now'
    out=$(rtcwake -m no -t "$1" 2>&1) || no "rtcwake: ${out##*$'\n'}"
    out=$(cat "$RTC/wakealarm")
    # rtcwake moves it by as much as the two clocks differ
    [ -n "$out" ] && [ "$(apart "$out" "$1")" -le 120 ] || no 'the clock did not keep the time it was given'
}

case "$1" in
    check) check ;;
    set) check; arm "$2" ;;
    off) check; arm "$2"; out=$(rtcwake -m off -t "$2" 2>&1) || no "rtcwake: ${out##*$'\n'}" ;;
    sleep) check; arm "$2"; out=$(rtcwake -m mem -t "$2" 2>&1) || no "rtcwake: ${out##*$'\n'}" ;;
    *) no 'check, set, off or sleep' ;;
esac
echo ok
POWER
    sudo chmod 755 "$file.new"
    sudo mv -f "$file.new" "$file"
    # sudo skips a file with a dot in its name, so a broken rule never counts: it would lock everybody out
    printf '%s\n' '# Botfarm: the agent switches this computer off until a time (its install.sh)' \
        "$(id -un) ALL=(root) NOPASSWD: /usr/local/sbin/botfarm-power" | sudo tee "$rule.new" >/dev/null
    sudo chmod 440 "$rule.new"
    sudo visudo -c -f "$rule.new" >/dev/null || { sudo rm -f "$rule.new"; die 'the sudo rule for botfarm-power is not valid here'; }
    sudo mv -f "$rule.new" "$rule"
    echo "Can it? $(sudo "$file" check)"
}

mysqld_version() { LD_LIBRARY_PATH="$MYSQL/lib" "$MYSQL/bin/mysqld" --version 2>/dev/null; }
link_libaio() {
    # The tarball's mysqld wants libaio.so.1; Ubuntu 24.04 names it libaio.so.1t64. The agent puts mysql/lib
    # on LD_LIBRARY_PATH
    ldconfig -p | grep 'libaio\.so\.1 ' >/dev/null && return
    local aio
    aio=$(ldconfig -p | awk '/libaio\.so\.1t64 / && !found {print $NF; found = 1}')
    [ -n "$aio" ] || die 'libaio is installed, but ldconfig does not know it'
    ln -sfn "$aio" "$MYSQL/lib/libaio.so.1"
}
install_mysql() {
    say "MySQL $MYSQL_VERSION"
    if [[ "$(mysqld_version || true)" != *"Ver $MYSQL_VERSION "* ]]; then
        # The glibc2.28 builds (~900 MB; no minimal one): the glibc2.17 builds' mysql client wants
        # libncurses.so.5, which Ubuntu has not shipped since 24.04, and the agent needs that client
        local file
        file="mysql-$MYSQL_VERSION-linux-glibc2.28-$(uname -m).tar.xz"
        # Under another name until it is whole: a download cut off must not look like a MySQL
        rm -rf "$MYSQL.new"
        mkdir -p "$MYSQL.new"
        curl -fL --progress-bar "https://downloads.mysql.com/archives/get/p/23/file/$file" | tar xJf - -C "$MYSQL.new" --strip-components=1
        rm -rf "$MYSQL"
        mv "$MYSQL.new" "$MYSQL"
        mkdir -p "$MYSQL/lib"
        link_libaio
    fi
    mysqld_version || die "$MYSQL/bin/mysqld does not run: LD_LIBRARY_PATH=$MYSQL/lib ldd $MYSQL/bin/mysqld says what it lacks"
    LD_LIBRARY_PATH="$MYSQL/lib" "$MYSQL/bin/mysql" --version || die "$MYSQL/bin/mysql does not run, and the agent needs it"
}

install_agent() {
    say "Agent $VERSION"
    mkdir -p "$AGENT/releases" "$AGENT/bin"
    chmod 700 "$AGENT" # the client's token will be in it
    local old new="$AGENT/.install"
    old=$(readlink "$AGENT/current" || true)
    if [ "$old" != "releases/$VERSION" ] || [ ! -x "$AGENT/current/bin/botfarm-agent" ]; then
        # Not in releases/: a running agent clears that directory when it updates itself
        rm -rf "$new"
        mkdir "$new"
        # %2B: a + in a URL's path is safer encoded
        curl -fsSL -o "$new.tar.gz" "$SERVER/install/release/${VERSION/+/%2B}.tar.gz?token=$TOKEN"
        [ "$(sha256sum "$new.tar.gz" | cut -d' ' -f1)" = "$SHA256" ] || die 'the agent did not arrive whole: run the same command again'
        tar xzf "$new.tar.gz" -C "$new"
        rm -f "$new.tar.gz"
        "$new/bin/botfarm-agent" help >/dev/null || die 'this agent does not run here'
        # One that runs (this is a second install) says its goodbye before its release is changed under it
        systemctl --user stop "$UNIT" 2>/dev/null || true
        rm -rf "${AGENT:?}/releases/$VERSION"
        mv "$new" "$AGENT/releases/$VERSION"
        [ -z "$old" ] || [ "$old" = "releases/$VERSION" ] || ln -sfn "$old" "$AGENT/previous"
        ln -sfn "releases/$VERSION" "$AGENT/current"
        rm -f "$AGENT/launcher.failures"
    fi
    # A copy: the launcher must outlive the release it starts, and goes back from it when it fails
    cp "$AGENT/current/agent/bin/launcher" "$AGENT/bin/launcher.new"
    chmod 755 "$AGENT/bin/launcher.new"
    mv -f "$AGENT/bin/launcher.new" "$AGENT/bin/launcher"
}

enroll() {
    say Enrollment
    local force=
    if [ -f "$AGENT/agent.json" ]; then
        # Its token still works? Then nothing is to be done, and this link's stays unused
        if "$AGENT/current/bin/botfarm-agent" self-test; then
            echo "Enrolled already as $(config name)"
            return
        fi
        echo 'The enrollment here does not work any more (above): enrolling again'
        [ -n "$NAME" ] || NAME=$(config name) || die 'agent.json is damaged: pass the name with --name'
        force=1
    fi
    "$AGENT/current/bin/botfarm-agent" enroll --server "$SERVER" --token "$TOKEN" --name "$NAME" \
        ${LOCATION:+--location "$LOCATION"} ${force:+--force} | grep -v '^Start the agent'
}
# One value of agent.json
config() { php -r '$c = json_decode((string) file_get_contents($argv[1]), true); if (!isset($c[$argv[2]])) exit(1); echo $c[$argv[2]];' "$AGENT/agent.json" "$1"; }

# Running, and the server has answered it
agent_answers() {
    "$AGENT/current/bin/botfarm-agent" status --json 2>/dev/null |
        php -r '$s = json_decode(stream_get_contents(STDIN), true); exit(($s["running"] ?? false) && isset($s["last_ok_at"]) ? 0 : 1);'
}
start_service() {
    say Service
    local units="$HOME/.config/systemd/user" i
    mkdir -p "$units"
    cp "$AGENT/current/agent/install/$UNIT" "$units/$UNIT"
    systemctl --user daemon-reload
    systemctl --user enable "$UNIT"
    systemctl --user restart "$UNIT"
    # MySQL comes before the first heartbeat, and its first start makes its data directory
    echo 'Waiting for its first heartbeat (up to 2 min)'
    for ((i = 0; i < 120; i++)); do
        agent_answers && return
        sleep 1
    done
    die 'the agent was started, but has not reached the server: journalctl --user -u botfarm-agent -n 50'
}

main() {
    NAME= LOCATION=
    while [ $# -gt 0 ]; do
        case "$1" in
            --name) [ $# -ge 2 ] || die '--name needs a value'; NAME=$2; shift 2 ;;
            --location) [ $# -ge 2 ] || die '--location needs a value'; LOCATION=$2; shift 2 ;;
            *) die "unknown argument: $1 (there are --name N and --location L)" ;;
        esac
    done
    [ -z "$NAME" ] || valid_name "$NAME" || die "a client's name is made of a-z, 0-9 and -, got '$NAME'"
    check_computer
    # The questions first, and everything that needs sudo before the long download: its password is
    # forgotten after 15 min
    choose_name
    ask_sudo
    need_systemd
    install_packages
    [ -n "$NAME" ] || NAME=$(config name || true) # enrolled already
    name_on_tailnet
    user_systemd
    goodbye_before_network
    allow_power_off
    install_mysql
    install_agent
    enroll
    start_service
    say Ready
    echo "$(config name) plays for the farm: $SERVER/clients/$(config client_id)"
    if is_wsl; then
        cat <<'WSL'

On Windows there is one more step: WSL stops this distro about 15 s after its last window closes, and the
agent with it. Until the Windows script exists (PLAN.md, H3), leave this open in a PowerShell window:
  wsl.exe --exec sleep infinity
WSL
    fi
}

# On the last line, so that a download cut off halfway runs nothing. No command may read the rest of the
# script from stdin
main "$@" </dev/null
