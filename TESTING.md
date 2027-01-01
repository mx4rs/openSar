# Verification / Проверки

## 0.1.13

Local WordPress Studio, WordPress 7.2, PHP 8.4, SQLite. Synthetic data only.
Локальная проверка WordPress Studio на вымышленных данных.

| Scenario / Сценарий | Result / Результат |
| --- | --- |
| Clean ZIP via dashboard / Чистая установка | 34 SAR tables, first admin, deactivation and reactivation passed / 34 таблицы, назначение администратора и повторная активация |
| Active 0.1.12 → 0.1.13 via dashboard / Замена через админку | One active copy, 26 identical packaged files / Одна активная копия, 26 файлов совпали с ZIP |
| Before vs after / Сравнение со снимком | Report, region, two bindings, WordPress capabilities and upload limit unchanged / Заявка, регион, два назначения, права и лимит сохранены |
| Browser / Браузер | EN and RU dashboard, admin, CSS and JS loaded / Открыты оба языка приложения и админки |
| REST | Anonymous reports 401, searcher reports and bindings 403, searcher searches 200, admin conversion 201, repeated bootstrap and last-admin suspension 409 / Проверены ограничения ролей и создание поиска |
| Package / Архив | PHP lint, Node syntax, ZIP entries and extracted SHA-256 verified / Синтаксис, имена записей и хеши после распаковки проверены |

The searcher check used WordPress user context via WP-CLI. The administrator used a browser. No schema change. No custom AJAX endpoint. No field acceptance or independent audit.

Права поисковика проверялись в контексте пользователя через WP-CLI, администратора — в браузере. Схема не менялась. Отдельных обработчиков AJAX нет. Полевой приёмки и независимого аудита не было.

## Before operational deployment / До рабочего запуска

- Repeat both installation scenarios on Linux with MySQL and MariaDB, minimum supported versions and real cache settings. Test concurrent updates and replay after permissions change.
- Exercise restricted files, backup restoration, session revocation, every scope, role and mobile layout. Simulate loss of connectivity during group return.
- Повторите обе установки на Linux с MySQL и MariaDB, минимальными версиями и рабочим кешем. Проверьте параллельные изменения и повтор команды после смены прав.
- Проверьте закрытые вложения, восстановление копий, отзыв сессий, все роли и области, мобильные экраны и потерю связи при возвращении группы.

## 0.1.14 · Interface languages / Языки интерфейса

WordPress Studio 7.2, PHP 8.4, SQLite. Clean installation and dashboard replacement of active 0.1.13 passed. All 27 installed files matched the ZIP on both sites. The upgrade preserved the existing search, report, region, bindings, WordPress capabilities and plugin settings. Reactivation retained the selected language.

English was the default with Russian WordPress profiles. The browser test covered all three languages, profile settings and mobile selection at 375 CSS pixels. Navigation was rendered with simulated role responses for all 10 roles in all three languages. The administrator used a browser. The searcher was checked separately using WordPress user context. Invalid language and missing nonce returned HTTP 400 and 403 respectively. Run `python scripts/test_languages.py` for translation gate regression cases.

На чистом сайте проверены установка и повторная активация. На втором сайте выполнена замена активной версии 0.1.13 с сохранением данных и прав. На обоих сайтах все 27 файлов совпали с ZIP. Проверены три языка, личные настройки и мобильное меню при ширине 375 пикселей. Для проверки меню 10 ролей использовались имитации ответов API. Администратор проверен в браузере, поисковик — отдельно в контексте WordPress. Полный цикл работы каждой роли на физических устройствах не проверялся.

## 0.1.15 · Қазақша

WordPress Studio 7.2, PHP 8.4, SQLite. Clean installation, deactivation and reactivation passed. Dashboard replacement of the published 0.1.14 ZIP preserved 34 tables, assignments, settings and the previous language. Both sites matched the 28 packaged files. The browser test covered Kazakh selection on a 390 px viewport, the six plugin settings tabs and a synthetic report, search, groups and tasks. Navigation used simulated responses for ten roles. The searcher was checked separately in WordPress. Physical devices and native-speaker review remain outstanding.

В WordPress Studio проверены чистая установка, повторная активация и обновление с 0.1.14. Данные и права сохранены. Казахский проверен в мобильном режиме браузера, настройках и учебном поиске. Для меню десяти ролей использовались тестовые ответы API. Проверка носителем языка и на физических устройствах остаётся открытой.

## 0.2.0 local preview

WordPress Studio 7.2, PHP 8.4, SQLite. Synthetic data only. Earlier four-language ZIP 2e26d852ed198a8f0f8d46380c6841f644ec39167c022ebdf3d68617bd0b171c. Dashboard replacement of active 0.1.15 on OpenSAR KK Upgrade preserved all 34 SAR tables, capabilities, preferences and options. One plugin folder, 31 files matched. Kazakh admin and workspace checked at 375 CSS pixels. No attachment in the upgrade snapshot.

Earlier three-language build only: clean install on OpenSAR 020 Fresh, first admin, deactivate/reactivate, active 0.1.14 replacement on QA, 30 files, EN/RU/UK mobile menu and desktop, global role reads, unauthorized replay 403, restricted file metadata request 200/404, suspended searches 403. Concurrent browser requests on Fresh (scripts/race.js, syntheticRace in the workspace on localhost port 8888) returned 200/409 for assignment, 201/409 for departure and 200/409 for return. One completed deployment, no active people left. This does not establish production parallelism.

Run php scripts/privacy.php with Sodium and PDO SQLite for disposable migration, rollback and retention fixtures. Run php scripts/permissions.php, python scripts/check_languages.py, python scripts/test_languages.py and python scripts/build.py. See [data map and routes](docs/verification-020.md).

Остаются открытыми чистая установка финальной четырёхъязычной сборки, полноценная проверка всех областей и ролей на всех языках, передача вложений при обновлении, аварийное восстановление, MFA, потеря сети и устройства. Тест миграции использовал адаптер SQLite в памяти. Docker отсутствует, WSL не показал дистрибутивов для Linux MySQL и MariaDB. Независимый аудит и полевые испытания не проводились.

## 0.2.0 · File rotation candidate

Local Studio 7.2, PHP 8.4, SQLite. SHA-256 fbd91e71162f5798e770b5f3706c1e9840cb8c7d3a76e87deea0d7b2b80f0396. The following supersedes earlier results for this build.

- OpenSAR RC020 Acceptance. Clean dashboard upload, activation, administrator setup, deactivation and reactivation. One installed folder, 31 files matching the archive.
- OpenSAR RC020 Upgrade. Repacked installed 0.1.15 files matched commit 0237bf3 after newline normalization. Installed via dashboard. Created two assignments, a report, a search and a private text attachment. Backed up SQLite and private bytes separately. Restored snapshot into an in-memory SQLite database and verified integrity and attachment SHA-256. Dashboard confirmed both versions and replaced the active copy. One plugin folder, 31 matching files, all 34 SAR tables unchanged, account permissions and options unchanged.
- WordPress REST applications/searches/file by role. Anonymous 401/401/401, searcher 403/200/404, administrator 200/200/200. Browser received original bytes with private no-store headers. Workspace JS and CSS returned 200. Language selections ru, uk, kk and en persisted into the admin panel. Security Center had no horizontal overflow at 375 CSS pixels.
- Standalone PHP with Sodium and PDO SQLite. File migration from plain storage, version 1 to 2 rotation, damaged file refusal, retry, restoration and digest verification. The permission matcher passed seven baseline and 1176 scoped assertions. Synthetic tests only.
- One-minute idle policy on Acceptance with drafts disabled. Two authenticated browser tabs were open. One redirected to the public site, the second removed the workspace and showed the lock notice. Reopening the workspace required WordPress login.
- Current limitations. No Linux distribution installed in WSL, no Docker or Podman, no MFA provider configured on either RC site. Offline recovery, MFA enforcement, real-device tests, all role/language combinations and full disaster recovery on another WordPress instance remain unverified. Only the contact fields described in SECURITY.md have a cleanup action. No automated expiry of cases, histories, attachments, audit, command results or external backups. Partial encryption only. No operational approval.
