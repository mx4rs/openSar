# Security and privacy / Безопасность

## English

Treat all records, attachments, logs and backups as sensitive. Before real operations arrange an independent review of permissions, hosting, consent, retention, recovery and local requirements. Use a dedicated origin, HTTPS, individual accounts and MFA. Exclude the workspace, REST namespace, login and admin from shared caches, analytics and recording tools. Other code on the origin can access browser data.

Drafts in sessionStorage can include contacts and notes. The app checks a 24-hour age limit on retrieval. This does not guarantee deletion by a deadline. Use managed devices, sign out, close tabs and clear site data. Removing the plugin does not erase operational records. Review database contents including audit history, command replay records and backups when implementing retention.

Uploads require a writable private directory outside every web root. Set `define( 'SAR_CONTROL_PRIVATE_DIR', '/srv/private/sar' );` in wp-config.php using your own absolute path. Check **SAR Control → Files**, then verify no public alias, CDN or alternate hostname serves it. Changing the path does not move files. Restrict filesystem access and scan uploads independently. Test access with an unauthorized account.

Report vulnerabilities privately through GitHub Security Advisories if enabled. If unavailable, request a private contact without disclosing details. Never attach real case data, URLs containing credentials, database exports or browser traces to public issues.

## Русский

Считайте записи, вложения, журналы и резервные копии конфиденциальными. До реального применения организуйте независимую проверку прав, хостинга, согласий, сроков хранения, восстановления и местных требований. Используйте отдельный домен, HTTPS, личные аккаунты и MFA. Исключите приложение, REST API, вход и админку из общего кеша, аналитики и записи сессий. Скрипты на том же домене могут читать данные браузера.

Черновики в sessionStorage могут содержать контакты и заметки. При чтении приложение проверяет срок 24 часа. Автоматическое удаление к определённому часу не гарантируется. Используйте управляемые устройства, выходите из аккаунта, закрывайте вкладки и очищайте данные сайта. Удаление плагина оставляет рабочие записи. Учтите журнал, записи повторных команд и резервные копии в политике хранения.

Для вложений создайте закрытый каталог с правом записи вне всех веб-корней. Добавьте в wp-config.php строку `define( 'SAR_CONTROL_PRIVATE_DIR', '/srv/private/sar' );` со своим абсолютным путём. Проверьте **SAR Control → Файлы** и отсутствие прямого доступа через другие домены, CDN и псевдонимы. Смена пути не переносит файлы. Ограничьте доступ на сервере, отдельно проверяйте вложения и испытайте скачивание под пользователем без прав.

Уязвимости сообщайте приватно через GitHub Security Advisories, если эта функция включена. Иначе запросите закрытый канал без технических подробностей. Не публикуйте реальные данные, ссылки с ключами, дампы и трассировки браузера.
