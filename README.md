# OpenSAR · SAR Control

[Русский](README.ru.md) · [Security](SECURITY.md) · [Verification](TESTING.md) · [Contributing](CONTRIBUTING.md)

A volunteer coordinator takes a missing-person report, logs follow-up calls and opens a search. The field team records who left base, which group took each task and who returned. OpenSAR keeps that handover in a private WordPress workspace. Teams host their own records and use existing WordPress accounts.

**Pilot 0.1.13. Use fictional data only.** Keep independent dispatch, communications and personnel accountability procedures. In-app alerts depend on connectivity and an open app. A publication marker does not distribute a bulletin.

## Install on an isolated test site

1. Use WordPress 6.6+ and PHP 8.1+ with mbstring and Fileinfo. Enable HTTPS outside localhost. See [tested environments and limits](TESTING.md).
2. Build with `python scripts/build.py` or use the separate **sar-control.zip** release asset when available. GitHub source snapshots have a different layout.
3. Choose **Plugins → Add Plugin → Upload Plugin**, select the ZIP, install and activate. The plugin remains at `wp-content/plugins/sar-control/sar-control.php`.
4. In **SAR Control**, assign the first administrator. Add a test region in **Regions**. Create individual WordPress accounts with minimal site privileges. In **Users and permissions**, find a member, choose a role and narrow its scope to a region, search or task where appropriate. A global role spans the team.
5. Choose **Open workspace** or add `?sar_control=1` to the site home URL. Use **Reports → New report** to enter a fictional case. Open it and choose **Create search**. Register participants, create a group, assign a task and verify return with your team.
6. Install Russian in WordPress to offer it in **Users → Profile → Language**. Russian profiles use Russian. Other locales use English. Existing records, including previously generated event text, retain their original language.

## Storage and upgrades

Review [storage and privacy](SECURITY.md) before enabling uploads. Data lives in WordPress tables, options, user metadata and a separate private file directory. Back these up together with the old ZIP. Rehearse restoration.

Upload the new ZIP over the active copy and verify both versions before choosing **Replace current with uploaded**. Stop if offered a second activation. Identify inactive duplicates by path and version, back them up outside the plugins directory and keep the active basename unchanged. Verify assignments, settings and sample records. For rollback restore a consistent snapshot of code, database and files.

## Project

The plugin uses same-origin WordPress REST routes under `sar-control/v1`. PHP modules in `includes/` enforce permissions and handle writes. The browser workspace and administration assets live in `assets/`. No separate application server or JavaScript build is required.

[GPL-2.0-or-later](LICENSE). Contributions are welcome, especially independent database testing, accessibility reviews and feedback from synthetic drills.
