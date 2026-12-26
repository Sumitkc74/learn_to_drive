#!/usr/bin/env python3
"""Tests for check-secrets.py: python scripts/check-secrets.test.py"""

import importlib.util
import tempfile
import unittest
from pathlib import Path

SPEC = importlib.util.spec_from_file_location(
    "check_secrets", Path(__file__).with_name("check-secrets.py"))
cs = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(cs)


class ScanFileTest(unittest.TestCase):
    def scan(self, name: str, content: str) -> list[str]:
        with tempfile.TemporaryDirectory(dir=cs.ROOT) as tmp:
            path = Path(tmp) / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(content, encoding="utf-8")
            return cs.scan_file(path)

    def test_env_file_is_forbidden_but_example_is_not(self):
        self.assertTrue(self.scan(".env", "APP_KEY=whatever\n"))
        self.assertTrue(self.scan(".env.production", "APP_KEY=whatever\n"))
        self.assertEqual([], self.scan(".env.example", "GEMINI_API_KEY=\n"))
        self.assertEqual([], self.scan(".env.staging.example", "DB_PASSWORD=changeme\n"))

    def test_example_env_with_real_looking_value_fails(self):
        findings = self.scan(".env.example", "GEMINI_API_KEY=sk-1234567890abcdef1234\n")
        self.assertEqual(1, len(findings))
        self.assertNotIn("sk-1234567890abcdef1234", findings[0])

    def test_provider_token_shapes_fail_without_echoing_value(self):
        token = "ghp_" + "A" * 36
        findings = self.scan("notes.txt", f"token is {token}\n")
        self.assertEqual(1, len(findings))
        self.assertIn("github-token", findings[0])
        self.assertNotIn(token, findings[0])

    def test_pasted_private_key_fails_but_pem_builder_code_does_not(self):
        self.assertTrue(self.scan("key.txt", "-----BEGIN PRIVATE KEY-----\nabc\n"))
        self.assertEqual([], self.scan(
            "WebPush.php", 'return "-----BEGIN PRIVATE KEY-----\\n".$body;\n'))

    def test_quoted_secret_assignment_fails_placeholder_passes(self):
        self.assertTrue(self.scan("config.php", "<?php return ['api_key' => 'livevalue1234567890'];\n"))
        self.assertEqual([], self.scan("config.php", "<?php return ['api_key' => env('API_KEY')];\n"))
        self.assertEqual([], self.scan("config.php", "<?php return ['password' => 'required|string|min:8'];\n"))

    def test_code_expressions_and_ternaries_pass(self):
        self.assertEqual([], self.scan(
            "auth.blade.php",
            '<input name="password" autocomplete="{{ $r ? \'new-password\' : \'current-password\' }}">\n'))
        self.assertEqual([], self.scan(
            "Auth.php", "<?php $token = $request->bearerToken(); $password = $data['password'];\n"))

    def test_allow_comment_opts_out_one_line(self):
        token = "ghp_" + "B" * 36
        self.assertEqual([], self.scan("fixture.txt", f"{token} secret-scan:allow\n"))


if __name__ == "__main__":
    unittest.main(verbosity=2)
