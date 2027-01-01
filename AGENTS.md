# OpenSAR project rules

Every user-facing change must ship in **English (en), Russian (ru) and Ukrainian (uk)** together. This applies to every role, desktop and mobile, the workspace, WordPress plugin settings, navigation items, forms, placeholders, tooltips, accessibility labels, status names, notifications, validation and API errors. Update all three translations whenever wording changes. Never defer a translation.

English is the default even on a localized WordPress site. Keep the explicit selection per account. Use sar_control_text in PHP and sarText in JavaScript with three nonempty literals in en, ru, uk order. Preserve dynamic values and markup across translations. Keep identifiers, commands, user content and stored records language independent. Translate system events for the reader.

Run python scripts/check_languages.py and python scripts/build.py before shipping. Test changed screens and all affected roles in each language, including mobile navigation, saved preferences and fallback. Missing translations block release. Automated checks supplement a contextual language review.

## Обязательное правило

Любой новый или изменённый текст интерфейса для любой роли добавляйте одновременно на английском, русском и украинском языках. Это относится также к меню, мобильным экранам, админке, подсказкам, доступности, статусам, уведомлениям и ошибкам. Проверяйте все три языка перед выпуском. Английский используется по умолчанию, выбор хранится отдельно для каждого пользователя.
