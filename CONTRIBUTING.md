# Contributing / Участие

Use synthetic examples. Include reproduction steps, expected behavior, WordPress, PHP and database versions. Keep English and Russian labels together. Never translate user data or API identifiers. Follow [security reporting](SECURITY.md).

Используйте вымышленные примеры. Укажите шаги, ожидаемый результат и версии WordPress, PHP и СУБД. Обновляйте оба языка вместе. Сохраняйте пользовательские данные и идентификаторы API. Для уязвимостей используйте [закрытый канал](SECURITY.md).

Run from the root with Python 3.10+, Node.js and PHP CLI. Set PHP_BIN for a nonstandard PHP path.
Запустите из корня с Python 3.10+, Node.js и PHP CLI. Путь к PHP можно указать в PHP_BIN.

```sh
php scripts/permissions.php
python scripts/build.py
git diff --check
git diff --cached --check
```

For releases, review the allowlist, inspect all changed files for sensitive data, repeat [both installation tests](TESTING.md), tag the version and attach only `dist/sar-control.zip` to the release. Enable private vulnerability reporting before publication.

Перед выпуском проверьте перечень поставки и изменения на чувствительные данные. Повторите [обе установки](TESTING.md), создайте тег версии и приложите к релизу только `dist/sar-control.zip`. До публикации включите приватные сообщения об уязвимостях.

## Interface languages / Языки интерфейса

Follow [AGENTS.md](AGENTS.md). Ship every interface change in English, Russian, Ukrainian and Kazakh together. Run `python scripts/check_languages.py` and test the affected screens for every role in all four languages.

Каждое изменение интерфейса выпускается сразу на английском, русском, украинском и казахском языках. Запустите проверку переводов и проверьте затронутые экраны во всех ролях на каждом языке.
