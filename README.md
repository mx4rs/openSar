![OpenSAR — Search and Rescue](docs/opensar.svg)

<div align="center">

**English** · [Русский](README.ru.md) · [Українська](README.uk.md) · [Қазақша](README.kk.md)　 | 　[Releases](https://github.com/mx4rs/openSar/releases)　 · 　[Issues](https://github.com/mx4rs/openSar/issues)　 · 　[Security](SECURITY.md)

**A self-hosted WordPress workspace for volunteer search and rescue teams.**

**[⬇ Download sar-control.zip · v0.1.15](https://github.com/mx4rs/openSar/releases/download/v0.1.15/sar-control.zip)**　 · 　**[Share feedback](https://github.com/mx4rs/openSar/issues/new?template=feedback.yml)**

**[Roadmap](ROADMAP.md)**　 · 　**[Team testing guide](docs/TEAM-TESTING.md)**

[![OpenSAR CI](https://github.com/mx4rs/openSar/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/mx4rs/openSar/actions/workflows/ci.yml)

</div>

> [!WARNING]
> **OpenSAR is in development and testing.** Use a separate test site and fictional data only. Do not rely on this build to coordinate a real search, dispatch volunteers or track their safety.
>
> **Everyone is welcome to test.** Try a practice handover and [tell us where you got stuck](https://github.com/mx4rs/openSar/issues/new?template=feedback.yml). Public issues must never contain real names, phone numbers, coordinates or case files.

## Why we build OpenSAR

**We believe even the smallest search and rescue team should have access to tools that help them coordinate.** Volunteers help families find missing loved ones. Even a team of just a few people needs to know who took the first call, which areas have been checked and which groups are still out.

That’s why we’re building OpenSAR as a WordPress plugin. Our goal is for anyone who can install and configure WordPress to set up OpenSAR for their own team. The plugin uses the site’s database and user accounts. A volunteer can upload the ZIP and assign roles from the dashboard. This reduces the need for specialist IT support and eliminates the need for a separate application server.

## From the first call to the last group back

A coordinator logs a report and opens a search. The incoming shift can see which tasks still need a team, which groups are out and who has returned. In this drill, Alpha is on the north trail, Bravo has a task at the shelter and the west entrance still needs a group.

[![Desktop search workspace with three tasks, two groups and departure and return controls](docs/screenshots/desktop.png)](docs/screenshots/desktop.png)

### On mobile

<table>
<tr><th width="33%">Dashboard</th><th width="33%">Volunteer directory</th><th width="33%">Group check-in</th></tr>
<tr>
  <td><a href="docs/screenshots/mobile-home.png"><img src="docs/screenshots/mobile-home.png" alt="Dashboard" width="100%"></a></td>
  <td><a href="docs/screenshots/mobile-volunteers.png"><img src="docs/screenshots/mobile-volunteers.png" alt="Volunteer directory" width="100%"></a></td>
  <td><a href="docs/screenshots/mobile-groups.png"><img src="docs/screenshots/mobile-groups.png" alt="Group check-in" width="100%"></a></td>
</tr>
</table>

*Screenshots show OpenSAR 0.1.14 with fictional data. Select an image to enlarge it.*

## Test OpenSAR with your team

Can the next coordinator tell which group is still out without asking you? Try this short handover exercise with a teammate. You can participate even if you have no IT staff. Use a separate test site and fictional data only.

**[Team testing guide](docs/TEAM-TESTING.md)** · [Report a team drill](https://github.com/mx4rs/openSar/issues/new?template=drill-en.yml)

1. **At intake**, create a fictional report. Record a call and decide who should follow up.
2. **At headquarters**, convert the report into a search. Register volunteers, form two groups and assign a task to each.
3. **At shift change**, ask a teammate to identify the group still out and record its return. Which details did they have to ask you for?

**[Send your observations](https://github.com/mx4rs/openSar/issues/new?template=feedback.yml)** in English, Russian, Ukrainian or Kazakh. Include your device, role and plugin version. Report security concerns [privately](SECURITY.md).

## Install on an isolated test site

1. Use WordPress 6.6+ and PHP 8.1+ with mbstring and Fileinfo. Enable HTTPS outside localhost. See [tested environments and limits](TESTING.md).
2. **[⬇ Download sar-control.zip · v0.1.15](https://github.com/mx4rs/openSar/releases/download/v0.1.15/sar-control.zip)** · [Release notes](https://github.com/mx4rs/openSar/releases/tag/v0.1.15). Choose the plugin ZIP. GitHub source snapshots have a different layout.
3. Choose **Plugins → Add Plugin → Upload Plugin**, select the ZIP, install and activate. The plugin remains at `wp-content/plugins/sar-control/sar-control.php`.
4. In **SAR Control**, assign the first administrator. Add a test region in **Regions**. Create individual WordPress accounts with minimal site privileges. In **Users and permissions**, find a member, choose a role and narrow its scope to a region, search or task where appropriate. A global role spans the team.
5. Choose **Open workspace** or add `?sar_control=1` to the site home URL. Use **Reports → New report** to enter a fictional case. Open it and choose **Create search**. Register participants, create a group, assign a task and verify return with your team.
6. English is the default for every account regardless of WordPress language. Choose **Interface language → English / Русский / Українська / Қазақша → Save language** by your name or under **More** on mobile. Administrators can also use **SAR Control → My profile**. Save your work first. The workspace reloads. The choice applies to your account only, without language packs. Existing user content stays unchanged.

## Storage and upgrades

Review [storage and privacy](SECURITY.md) before enabling uploads. Data lives in WordPress tables, options, user metadata and a separate private file directory. Back these up together with the old ZIP. Rehearse restoration.

Upload the new ZIP over the active copy and verify both versions before choosing **Replace current with uploaded**. Stop if offered a second activation. Identify inactive duplicates by path and version, back them up outside the plugins directory and keep the active basename unchanged. Verify assignments, settings and sample records. For rollback restore a consistent snapshot of code, database and files.

## Project

The plugin uses same-origin WordPress REST routes under `sar-control/v1`. PHP modules in `includes/` enforce permissions and handle writes. The browser workspace and administration assets live in `assets/`. No separate application server or JavaScript build is required.

[GPL-2.0-or-later](LICENSE). Contributions are welcome, especially independent database testing, accessibility reviews and feedback from synthetic drills.
