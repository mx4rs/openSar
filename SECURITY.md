# Security and privacy / Безопасность

## English

Treat all records, attachments, logs and backups as sensitive. Before real operations arrange an independent review of permissions, hosting, consent, retention, recovery and local requirements. Use a dedicated origin, HTTPS, individual accounts and MFA. Exclude the workspace, REST namespace, login and admin from shared caches, analytics and recording tools. Other code on the origin can access browser data.

Drafts in sessionStorage can include contacts and notes. The default age limit is 24 hours and can be changed. This does not guarantee deletion by a deadline. Use managed devices, sign out, close tabs and clear site data. Removing the plugin does not erase operational records. Review database contents including audit history, command replay records and backups when implementing retention.

Uploads require a writable private directory outside every web root. Set `define( 'SAR_CONTROL_PRIVATE_DIR', '/srv/private/sar' );` in wp-config.php using your own absolute path. Check **SAR Control → Files**, then verify no public alias, CDN or alternate hostname serves it. Changing the path does not move files. Restrict filesystem access and scan uploads independently. Test access with an unauthorized account.

Report vulnerabilities privately through GitHub Security Advisories if enabled. If unavailable, request a private contact without disclosing details. Never attach real case data, URLs containing credentials, database exports or browser traces to public issues.

## Русский

Считайте записи, вложения, журналы и резервные копии конфиденциальными. До реального применения организуйте независимую проверку прав, хостинга, согласий, сроков хранения, восстановления и местных требований. Используйте отдельный домен, HTTPS, личные аккаунты и MFA. Исключите приложение, REST API, вход и админку из общего кеша, аналитики и записи сессий. Скрипты на том же домене могут читать данные браузера.

Черновики в sessionStorage могут содержать контакты и заметки. Срок по умолчанию составляет 24 часа, его можно изменить. Автоматическое удаление к определённому часу не гарантируется. Используйте управляемые устройства, выходите из аккаунта, закрывайте вкладки и очищайте данные сайта. Удаление плагина оставляет рабочие записи. Учтите журнал, записи повторных команд и резервные копии в политике хранения.

Для вложений создайте закрытый каталог с правом записи вне всех веб-корней. Добавьте в wp-config.php строку `define( 'SAR_CONTROL_PRIVATE_DIR', '/srv/private/sar' );` со своим абсолютным путём. Проверьте **SAR Control → Файлы** и отсутствие прямого доступа через другие домены, CDN и псевдонимы. Смена пути не переносит файлы. Ограничьте доступ на сервере, отдельно проверяйте вложения и испытайте скачивание под пользователем без прав.

Уязвимости сообщайте приватно через GitHub Security Advisories, если эта функция включена. Иначе запросите закрытый канал без технических подробностей. Не публикуйте реальные данные, ссылки с ключами, дампы и трассировки браузера.

## 0.2.0 preview · Storage and recovery

Default storage remains plaintext. On an isolated clone, freeze writes and take a consistent database, private directory and plugin snapshot. Back up keys separately. Verify a restore before changing anything. Use PHP Sodium. Generate a fresh 32-byte random key per version with a secure generator, encode as Base64, and inject it from a secret manager outside the web root. Set SAR_CONTROL_KEYS in wp-config.php to an array mapping integer versions to those strings and SAR_CONTROL_KEY_VERSION to the active integer starting at 1. Never commit keys. Deploy consistently to every worker.

Open SAR Control as a global SAR administrator with manage_options. Run Encrypt next batch repeatedly until the scan reports completion. Each run processes at most 20 detail rows and 20 command results. Once these finish, each pass verifies and rotates up to two private files by UUID. Keep the directory available and writes paused until completion. Interrupted passes can be repeated. Preserve the old keys until every backup that requires them expires. The current plugin requires every pinned key. For rotation append a higher version, retain every previous key and repeat. Missing or changed pinned keys block SAR REST. Restore the original key set. Do not remove pins. An unreadable or damaged file stops the batch. Restore its matching backup before continuing. A completed scan is not an integrity audit.

Only the four report JSON sections, command result bodies and private file bytes after migration use authenticated encryption. Names, primary contacts, locations, notes, file metadata, histories, notifications, audit, files awaiting migration, exports and browser drafts can remain readable. Search uses the plaintext name. A compromised server can access keys. Do not rely on this preview for real data.

Idle timeout defaults to off. Draft lifetime defaults to 1440 minutes and zero disables storage. Reload all tabs after policy changes. Offline locks cannot guarantee server logout. A lost device requires revoking WordPress sessions. Verify MFA independently. Contact cleanup defaults to off and only removes three fields on eligible closed intake records. It does not erase historical copies. Keep active cases exempt. Establish separate reviewed schedules for files, cases, audit, history, commands and backup media. Require transactional tables. Roll back by restoring matching database, private files, keys and code together, then verify permissions, file checksums and sample reads before reopening.

## 0.2.0 · Ключи и восстановление

Остановите запись на тестовой копии. Сохраните базу, закрытый каталог и код согласованно, ключи отдельно. Проверьте восстановление. Для PHP Sodium задайте в wp-config.php SAR_CONTROL_KEYS как массив целых номеров версий и строк Base64 из 32 случайных байтов каждая. Получайте ключи из защищённого источника вне веб-корня. SAR_CONTROL_KEY_VERSION — целое число от 1. На всех узлах должен быть одинаковый набор. Повторяйте обработку в Центре безопасности до завершения. При ротации добавьте больший номер, сохраните все старые ключи и повторите обработку. При ошибке восстановите исходный набор. Не удаляйте отметки ключей.

Шифруются четыре раздела JSON, ответы команд и содержимое файлов после миграции. Имена, основные контакты, координаты, история, уведомления, вложения до миграции и черновики могут оставаться открытыми. После обработки базы каждая порция проверяет и перешифровывает до двух вложений. При ошибке восстановите исходный файл из согласованной копии и повторите обработку. Сохраняйте все старые ключи. Откат требует совместного восстановления базы, файлов, ключей и кода. Сверьте права, контрольные суммы и чтение записей. По умолчанию блокировка и очистка отключены, срок черновиков 1440 минут. Ноль отключает сохранение. После изменения обновите все вкладки. При потере устройства отзовите сеансы WordPress. Очистка контактов не удаляет копии из истории и архивов.
