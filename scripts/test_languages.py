"""Regression cases for the language gate. Run with python scripts/test_languages.py."""
import unittest
from check_languages import validate


class Languages(unittest.TestCase):
    def test_valid(self):
        for text in [
            "sar_control_text( 'Region', 'Регион', 'Регіон' )",
            'sarText(`Name ${id}`, `Имя ${id}`, `Ім’я ${id}`)',
        ]:
            self.assertEqual(validate(text), 1)

    def test_kazakh_catalog(self):
        call = "sarText('Region', 'Регион', 'Регіон')"
        self.assertEqual(validate(call, {'Region': 'Өңір'}), 1)
        for catalog in [{}, {'Region': ''}, {'Region': '%d'}]:
            with self.assertRaises(ValueError):
                validate(call, catalog)

    def test_kazakh_templates(self):
        call = 'sarText(`Name ${id}`, `Имя ${id}`, `Ім’я ${id}`'
        self.assertEqual(validate(call + ', `Аты ${id}`)', {}), 1)
        for end in [')', ', `Аты`)', ', `Аты ${other}`)']:
            with self.assertRaises(ValueError):
                validate(call + end, {})

    def test_incomplete(self):
        for text in [
            "sar_control_text( 'Region', 'Регион' )",
            "sarText('Region', 'Регион', '')",
            "sarText('Регион', 'Регион', 'Регіон')",
            "sarText('Day %d', 'День %d', 'День')",
            "sarText('<b>Day</b>', '<b>День</b>', 'День')",
            '["reports", "Reports"]',
            "button('Add report', add)",
            "node.textContent = 'Reports'",
        ]:
            with self.subTest(text=text), self.assertRaises(ValueError):
                validate(text)


if __name__ == '__main__':
    unittest.main()
