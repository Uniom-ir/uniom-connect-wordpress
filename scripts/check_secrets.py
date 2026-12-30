#!/usr/bin/env python3
"""Secrets hygiene scanner for the Uniom Connect WordPress plugin repository.

Uses only the Python 3 standard library. Prints exact `path:line: rule_name`
entries and never prints matched secret values.
"""

from __future__ import annotations

import fnmatch
import os
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
MAX_FILE_BYTES = 5 * 1024 * 1024

FORBIDDEN_EXACT = {
    ".env",
    "antigravity.session",
    "id_rsa",
    "id_ed25519",
}
FORBIDDEN_GLOBS = (
    ".env.*",
    "*.pem",
    "*.key",
    "*.p12",
)

IGNORED_DIRS = {
    ".git",
    "node_modules",
    "vendor",
    "dist",
    "build",
    "__pycache__",
}
IGNORED_FILENAMES = {
    ".DS_Store",
    "Thumbs.db",
    ".phpunit.result.cache",
}
IGNORED_SUFFIXES = (
    ".zip",
    ".sha256",
    ".log",
    ".sqlite",
    ".db",
    ".pyc",
    ".bak",
    ".swp",
    ".tmp",
)

SELF_REL_PATHS = {
    "scripts/check_secrets.py",
}

SECRET_RULES: tuple[tuple[str, re.Pattern[str]], ...] = (
    ("gitlab-pat", re.compile(r"glpat-[A-Za-z0-9_-]{20,}")),
    ("github-token", re.compile(r"gh[pousr]_[A-Za-z0-9]{20,}")),
    ("github-fine-grained-pat", re.compile(r"github_pat_[A-Za-z0-9_]{20,}")),
    ("aws-access-key", re.compile(r"AKIA[0-9A-Z]{16}")),
    ("google-api-key", re.compile(r"AIza[0-9A-Za-z_-]{35}")),
    ("sk-api-key", re.compile(r"\bsk-[A-Za-z0-9_-]{20,}")),
    ("private-key-block", re.compile(r"-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----")),
    ("uniom-bot-api-key", re.compile(r"\buniom_[a-f0-9]{48}\b")),
    ("uniom-pat", re.compile(r"\bpat_[A-Za-z0-9_-]{24,}")),
    ("uniom-live-key", re.compile(r"\b(?:up|uk)_live_[A-Za-z0-9_-]{12,}")),
)

ASSIGNMENT_RE = re.compile(
    r"""(?i)\b(?:password|passwd|api_secret|client_secret|private_key)['"]?\s*(?:=>|[:=])\s*['"]([^'"]{12,})['"]"""
)

PLACEHOLDER_TOKENS = (
    "example",
    "placeholder",
    "changeme",
    "change-me",
    "change_me",
    "your-",
    "your_",
    "your ",
    "mock",
    "dummy",
    "fake",
    "sample",
    "redacted",
    "secret_here",
    "token_here",
    "replace_me",
    "replace-me",
    "xxxx",
    "****",
    "....",
    "<",
    ">",
    "${",
    "{{",
    "000000",
    "123456",
    "test_",
    "test-",
    "uniom_connect_",
)

SAFE_LINE_MARKERS = (
    "getenv(",
    "os.environ",
    "$_ENV",
    "$_SERVER",
    "re.compile(",
    "preg_match(",
    "__()",
    "esc_html__(",
    "esc_attr__(",
)


def is_forbidden_filename(name: str) -> bool:
    lower = name.lower()
    if lower in FORBIDDEN_EXACT:
        return True
    return any(fnmatch.fnmatch(lower, pat) for pat in FORBIDDEN_GLOBS)


def is_ignored_fallback_file(name: str) -> bool:
    if name in IGNORED_FILENAMES:
        return True
    lower = name.lower()
    if ".sqlite-" in lower:
        return True
    return any(lower.endswith(suffix) for suffix in IGNORED_SUFFIXES)


def is_safe_pat(token: str) -> bool:
    lower = token.lower()
    return any(
        marker in lower
        for marker in ("mock", "example", "sample", "placeholder", "dummy", "test", "your_", "your-", "xxxx", "0000", "123456")
    )


def is_safe_assignment_value(value: str, line: str) -> bool:
    lower_val = value.lower().strip()
    if not lower_val:
        return True
    if any(marker in line for marker in SAFE_LINE_MARKERS):
        return True
    if any(tok in lower_val for tok in PLACEHOLDER_TOKENS):
        return True
    if lower_val.startswith("env(") or lower_val.startswith("wp_"):
        return True
    # Translation / UI strings containing multiple words are not secret literals.
    if " " in lower_val and len(lower_val.split()) >= 3:
        return True
    # Repeated single character placeholders.
    if len(set(lower_val)) <= 2:
        return True
    return False


def iter_repo_files() -> list[tuple[str, Path]]:
    """Return (posix_rel_path, absolute_path) entries to inspect."""
    if (ROOT / ".git").exists():
        try:
            proc = subprocess.run(
                ["git", "-C", str(ROOT), "ls-files", "-z"],
                check=True,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
            )
            entries: list[tuple[str, Path]] = []
            for raw in proc.stdout.split(b"\x00"):
                if not raw:
                    continue
                rel = raw.decode("utf-8", errors="surrogateescape")
                full = ROOT / rel
                if full.is_file() and not full.is_symlink():
                    entries.append((rel.replace(os.sep, "/"), full))
            return sorted(entries, key=lambda item: item[0])
        except (OSError, subprocess.CalledProcessError):
            pass

    entries = []
    for dirpath, dirnames, filenames in os.walk(ROOT):
        dirnames[:] = sorted(d for d in dirnames if d not in IGNORED_DIRS)
        for fname in sorted(filenames):
            full = Path(dirpath) / fname
            if full.is_symlink() or not full.is_file():
                continue
            rel = full.relative_to(ROOT).as_posix()
            if is_forbidden_filename(fname):
                entries.append((rel, full))
                continue
            if is_ignored_fallback_file(fname):
                continue
            entries.append((rel, full))
    return sorted(entries, key=lambda item: item[0])


def scan_file(rel: str, path: Path) -> tuple[bool, list[str]]:
    """Scan a single file. Returns (was_scanned, findings)."""
    findings: list[str] = []

    if is_forbidden_filename(path.name):
        findings.append(f"{rel}:1: forbidden-filename")
        return True, findings

    if rel in SELF_REL_PATHS:
        return True, findings

    try:
        size = path.stat().st_size
    except OSError:
        return False, findings

    if size > MAX_FILE_BYTES:
        return False, findings

    try:
        data = path.read_bytes()
    except OSError:
        return False, findings

    if b"\x00" in data:
        return False, findings

    text = data.decode("utf-8", errors="replace")
    for line_no, line in enumerate(text.splitlines(), start=1):
        for rule_name, pattern in SECRET_RULES:
            for match in pattern.finditer(line):
                if rule_name == "uniom-pat" and is_safe_pat(match.group(0)):
                    continue
                findings.append(f"{rel}:{line_no}: {rule_name}")
                break

        for match in ASSIGNMENT_RE.finditer(line):
            value = match.group(1)
            if not is_safe_assignment_value(value, line):
                findings.append(f"{rel}:{line_no}: hardcoded-secret-assignment")
                break

    return True, findings


def main() -> int:
    entries = iter_repo_files()
    scanned = 0
    all_findings: list[str] = []

    for rel, path in entries:
        counted, findings = scan_file(rel, path)
        if counted:
            scanned += 1
        all_findings.extend(findings)

    if all_findings:
        for item in all_findings:
            print(item)
        print(f"SECRETS SCAN FAILED: {scanned} files scanned, {len(all_findings)} finding(s)", file=sys.stderr)
        return 1

    print(f"SECRETS SCAN OK: {scanned} files scanned, 0 findings")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
