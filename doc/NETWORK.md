# Network: Tailscale

Every computer of the farm is on Pavel's **tailnet**, a private network where each device reaches
every other through NAT, with no port opened anywhere (PLAN.md, D-BF-4). The server listens on
`127.0.0.1` and on the Mac's Tailscale address only.

**It is free** for this: the Personal plan costs $0, for non-commercial use, up to 6 users and any
number of their own devices (tailscale.com/pricing, checked 2026-12-23). Sign up with a Gmail, Apple
or GitHub account: a login on a domain of one's own counts as a business and gets a trial instead.

## 1. The Mac

1. Install the **Standalone** app from <https://tailscale.com/download/mac> (the variant Tailscale
   recommends; the App Store's works too) and log in.
2. In its Settings, install the **CLI** (*CLI integration*), so that `tailscale status` works in a
   terminal. The server also finds the app without it.
3. Within a minute the running server listens on the Tailscale address too. No restart is needed.

## 2. Each client (Linux, or WSL on Windows)

1. On WSL, turn systemd on. In `/etc/wsl.conf`:
   ```
   [boot]
   systemd=true
   ```
   then `wsl --shutdown` in PowerShell, and open the distro again.
2. Install Tailscale **inside WSL**, with the client's farm name (`lenovo`, say) as its name
   on the tailnet:
   ```sh
   curl -fsSL https://tailscale.com/install.sh | sh
   sudo tailscale up --ssh --hostname=<client>
   ```
   It prints a link: open it and log in with the same account. If the farm's name for the client and
   the tailnet's differ, the dashboard's `ssh` command doesn't work, and `doctor` says so.

   If the install script stops at `apt-get update` because `ppa:ondrej/php` changed its label: that PPA is
   frozen, and our installer removes it too. `sudo rm /etc/apt/sources.list.d/*ondrej*php*`, then run it again.
3. The rest is one command. On the Mac, `bin/farm agent publish` once, then `bin/farm enroll-token`: it prints the
   `curl … | bash` line to run on the client. It installs PHP, MySQL and the agent, enrolls it and starts it as a
   service (PLAN.md §9.2). It is safe to run again. Afterwards, on the client:
   ```sh
   systemctl --user status botfarm-agent
   journalctl --user -u botfarm-agent -f
   ```

**Don't install the Windows app on the same computer.** Tailscale's own advice is the opposite of
ours: Windows only, not WSL (<https://tailscale.com/kb/1295/install-windows-wsl2>). Both at once is what
breaks, because the packets of one don't fit into the other's. We choose WSL, because the agent and SSH
live there, and the Windows app gives no SSH into WSL. The spike below checks that it holds.

## 3. The admin console (<https://login.tailscale.com/admin>)

- **DNS**: MagicDNS on (new tailnets have it), so that names work.
- **Machines**, each client and the Mac: ⋯ → **Disable key expiry**. Otherwise a computer drops off
  180 days after its login, and the one abroad can't be logged in again from here.
- **Access controls**: nothing to change. The default policy lets Pavel's devices reach each other, and
  lets him `ssh` into his own, after a login in the browser every 12 hours (`"action": "check"`).

## 4. Check

```sh
bin/botfarm-server doctor
```
It checks that Tailscale is up, that the server listens where it should and nowhere else, and for each
client its last heartbeat, its clock (over 30 s off is a warning), its name, its key expiry and
`tailscale ping`. It says what to do about each problem, and exits 1 if one of them stops a client.
A client that is turned off is only a warning. *Relayed by DERP* means no direct path was found:
slower, but it works.

- **The server's URL** is `http://<the Mac's 100.x address>:8787`, as `doctor` prints it. Not the Mac's name: each
  start of WSL overwrites `/etc/resolv.conf` and the names are gone (seen on `dell`, 2026-12-24). The address stays
  the same while the Mac stays on the tailnet. To move a client: change `server` in `~/.botfarm/agent/agent.json`,
  then `systemctl --user restart botfarm-agent`. `farm enroll-token`
  uses it by itself.
- **SSH to a client:** `ssh <user>@<client>`, from the client's page on the dashboard. The normal `ssh`
  works; Tailscale answers at the other end.
- **`doctor` is green, but a client can't reach the server:** `doctor` runs on the Mac, so it can't see
  the Mac's firewall. Look in System Settings → Network → Firewall: `php` must be allowed incoming
  connections. From the client: `curl -I http://<the Mac's 100.x address>:8787/`.

## 5. The spike on the attic laptop (H1, before H2)

What isn't known yet: whether Tailscale inside WSL comes back by itself. On the Mac, leave this running
in a terminal; the log shows each gap to within about 10 s:
```sh
while true; do echo "$(date +%T) $(tailscale ping --c=1 --timeout=3s --until-direct=false <client> 2>&1 | tail -1)"; sleep 5; done | tee ~/tailscale-spike.log
```
WSL stops a distro soon after its last window closes, until H3's scheduled task keeps it up. So before
each step run `wsl.exe --exec sleep infinity` in a PowerShell window and leave it open.

| # | Do on the laptop | Expect |
|---|---|---|
| 1 | In WSL: `curl -o /dev/null -w '%{http_code} %{speed_download}\n' http://<mac>.<tailnet>.ts.net:8787/assets/app.css`, and `ssh <user>@<client>` from the Mac, then `ls -R /usr/share` there | `200`, and the long listing doesn't hang (a hang is the packet size problem) |
| 2 | `wsl --shutdown`, then open WSL again | pong within a minute, without a login |
| 3 | Reboot Windows, log in, open WSL | the same (coming back without anyone logging in is H3's part) |
| 4 | Let Windows sleep for 10 min, then wake it | pong within a minute. Then `date` in WSL against the Mac's: how far off is the clock? |
| 5 | Sleep it overnight, wake it | the same |

The result goes into PLAN.md §9.1.

## 6. Ubuntu Server instead of WSL (`dell`)

Done on `dell`, 2026-12-24. On its own system the agent has all the memory, starts at boot without a login, and
needs no Windows script (PLAN.md §9.2, H3). Only the system that is booted runs: while the laptop is in Windows,
it is off the farm.

1. **Copy off what can't be replaced.** The installer changes the disk that Windows is on.
2. **In Windows**, make room with its own Disk Management: shrink `C:` by 60 GB (`61440` MB) and leave the space
   unallocated. It offers only 2.8 GB if a restore point sits near the end of the disk (seen on `dell`): delete the
   restore points and turn hibernation off (`powercfg /h off`, Fast Startup goes with it), then look again; after that,
   the page file. *Done on `dell` (2026-12-24): 60 GB are unallocated on the Samsung SSD, after `C:`.*
3. **Install Ubuntu Server 24.04** from a USB stick, with a network cable. Choose the custom storage layout: one ext4
   `/` in the free space. The default erases the whole disk. Tick *Install OpenSSH server*. The installer can be
   continued over SSH: its Help menu shows the address and the password.
   `dell` has an old BIOS and MBR disks, and **Windows starts from the hard disk** (WDC, its small active partition `D:`),
   not from the SSD. So choose the SSD as Ubuntu's boot device, leave the WDC disk alone, and put the SSD first in the
   BIOS's boot order. The hard disk in the BIOS's boot menu should then still start Windows (not tried yet).
4. **It must not sleep**, with the lid closed either (sleep broke `lenovo` twice and `dell` once, PLAN.md §9.3; to save electricity it
   will switch off instead):
   ```sh
   sudo systemctl mask sleep.target suspend.target hibernate.target hybrid-sleep.target
   sudo mkdir -p /etc/systemd/logind.conf.d
   printf '[Login]\nHandleLidSwitch=ignore\nHandleLidSwitchExternalPower=ignore\n' | sudo tee /etc/systemd/logind.conf.d/botfarm.conf
   ```
   then restart it.
5. **In Tailscale's admin console**, remove the old `dell` (the one in WSL), so that the name is free. Then §2 from its
   step 2, and §3's key expiry. Enrolled under the same name, it keeps its history on the dashboard.
6. **Check:** restart the laptop, don't log in. It is back on the dashboard by itself. Then WSL can be removed from
   Windows, after a look at what is still in it.
