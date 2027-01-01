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
