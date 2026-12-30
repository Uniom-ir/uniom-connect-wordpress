#!/usr/bin/env python3
"""Deterministic release packager for the Uniom Connect WordPress plugin.

Uses only the Python 3 standard library. Validates version consistency across
uniom-connect.php (header + constant) and readme.txt (Stable tag), checks
required files, builds a reproducible zip archive rooted at `uniom-connect/`,
verifies archive integrity, and writes a matching `.sha256` checksum file.
"""

from __future__ import annotations

import argparse
import hashlib
import os
import re
import sys
import tempfile
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PLUGIN_SLUG = "uniom-connect"
PLUGIN_DIR = ROOT

PAYLOAD_PATHS = (
    "uniom-connect.php",
    "uninstall.php",
    "readme.txt",
    "README.md",
    "CHANGELOG.md",
    "LICENSE",
    "admin",
    "assets",
    "includes",
    "languages",
    "public",
)

REQUIRED_FILES = (
    "uniom-connect.php",
    "uninstall.php",
    "readme.txt",
    "languages/uniom-connect-fa_IR.mo",
    "languages/uniom-connect-ar.mo",
)

FIXED_ZIP_TIME = (2026, 1, 1, 0, 0, 0)
FILE_MODE = 0o100644

HEADER_VERSION_RE = re.compile(r"^\s*\*\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?)\s*$", re.MULTILINE)
CONST_VERSION_RE = re.compile(r"define\(\s*'UNIOM_CONNECT_VERSION'\s*,\s*'([^']+)'\s*\)\s*;")
STABLE_TAG_RE = re.compile(r"^Stable tag:\s*([0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?)\s*$", re.MULTILINE)


def read_versions() -> str:
    main_php = PLUGIN_DIR / "uniom-connect.php"
    readme = PLUGIN_DIR / "readme.txt"

    if not main_php.is_file():
        raise ValueError(f"Missing plugin entry file: {main_php}")
    if not readme.is_file():
        raise ValueError(f"Missing readme file: {readme}")

    php_text = main_php.read_text(encoding="utf-8")
    readme_text = readme.read_text(encoding="utf-8")

    m_header = HEADER_VERSION_RE.search(php_text)
    m_const = CONST_VERSION_RE.search(php_text)
    m_stable = STABLE_TAG_RE.search(readme_text)

    if not m_header:
        raise ValueError("Could not find '* Version: X.Y.Z' header in uniom-connect.php")
    if not m_const:
        raise ValueError("Could not find UNIOM_CONNECT_VERSION define in uniom-connect.php")
    if not m_stable:
        raise ValueError("Could not find 'Stable tag: X.Y.Z' in readme.txt")

    v_header = m_header.group(1)
    v_const = m_const.group(1)
    v_stable = m_stable.group(1)

    if not (v_header == v_const == v_stable):
        raise ValueError(
            "Version mismatch across plugin metadata: "
            f"header={v_header!r}, UNIOM_CONNECT_VERSION={v_const!r}, readme.txt Stable tag={v_stable!r}"
        )
    return v_header


def check_required_files() -> None:
    missing: list[str] = []
    for rel in REQUIRED_FILES:
        target = PLUGIN_DIR / rel
        if not target.is_file() or target.stat().st_size == 0:
            missing.append(rel)
    if missing:
        raise ValueError(f"Missing or empty required files in {PLUGIN_SLUG}/: {', '.join(missing)}")


def is_excluded(rel_parts: tuple[str, ...]) -> bool:
    for part in rel_parts:
        if part in (".gitignore", ".DS_Store", "__MACOSX"):
            return True
        if part.startswith(".git"):
            return True
    name = rel_parts[-1]
    if name.endswith(".bak") or name.endswith(".swp"):
        return True
    return False


def collect_plugin_files() -> list[tuple[str, Path]]:
    items: list[tuple[str, Path]] = []
    for entry in PAYLOAD_PATHS:
        target = PLUGIN_DIR / entry
        if not target.exists():
            continue
        if target.is_file() and not target.is_symlink():
            if not is_excluded((entry,)):
                items.append((f"{PLUGIN_SLUG}/{entry}", target))
            continue
        if target.is_dir():
            for dirpath, dirnames, filenames in os.walk(target):
                rel_dir_parts = Path(dirpath).relative_to(PLUGIN_DIR).parts
                dirnames[:] = sorted(
                    d for d in dirnames if not is_excluded(rel_dir_parts + (d,))
                )
                for fname in sorted(filenames):
                    full = Path(dirpath) / fname
                    if full.is_symlink() or not full.is_file():
                        continue
                    rel_parts = rel_dir_parts + (fname,)
                    if is_excluded(rel_parts):
                        continue
                    arcname = f"{PLUGIN_SLUG}/{'/'.join(rel_parts)}"
                    items.append((arcname, full))
    items.sort(key=lambda pair: pair[0])
    return items


def build_zip(output_path: Path, files: list[tuple[str, Path]]) -> tuple[int, str]:
    output_path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=".uniom-pkg-", suffix=".zip", dir=str(output_path.parent))
    os.close(fd)
    tmp_path = Path(tmp_name)

    try:
        with zipfile.ZipFile(tmp_path, mode="w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
            for arcname, full in files:
                info = zipfile.ZipInfo(filename=arcname, date_time=FIXED_ZIP_TIME)
                info.compress_type = zipfile.ZIP_DEFLATED
                info.create_system = 3  # Unix
                info.external_attr = FILE_MODE << 16
                info.extra = b""
                info.comment = b""
                zf.writestr(info, full.read_bytes(), compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)

        with zipfile.ZipFile(tmp_path, mode="r") as zf:
            bad = zf.testzip()
            if bad is not None:
                raise ValueError(f"ZIP CRC integrity check failed on entry: {bad}")
            names = zf.namelist()
            if not names:
                raise ValueError("ZIP archive is empty")
            prefix = f"{PLUGIN_SLUG}/"
            for name in names:
                if not name.startswith(prefix):
                    raise ValueError(f"Archive entry lacks required '{prefix}' root prefix: {name}")
                if name.startswith("/") or ".." in Path(name).parts:
                    raise ValueError(f"Unsafe archive entry path: {name}")
            name_set = set(names)
            for req in REQUIRED_FILES:
                expected = f"{PLUGIN_SLUG}/{req}"
                if expected not in name_set:
                    raise ValueError(f"Required file missing from archive: {expected}")

        os.replace(tmp_path, output_path)
    except Exception:
        if tmp_path.exists():
            tmp_path.unlink()
        raise

    hasher = hashlib.sha256()
    with output_path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            hasher.update(chunk)
    digest = hasher.hexdigest()

    sha_path = Path(f"{output_path}.sha256")
    sha_path.write_text(f"{digest}  {output_path.name}\n", encoding="utf-8", newline="\n")

    return len(files), digest


def main() -> int:
    parser = argparse.ArgumentParser(description="Validate and package Uniom Connect WordPress plugin.")
    parser.add_argument("--expect-version", help="Fail if plugin version does not match (leading 'v' stripped).")
    parser.add_argument("--check-only", action="store_true", help="Validate version and required files without writing zip.")
    parser.add_argument("--output", help="Output zip path (default: dist/uniom-connect-<version>.zip).")
    args = parser.parse_args()

    try:
        version = read_versions()
        if args.expect_version:
            expected = args.expect_version.strip()
            if expected.startswith("v"):
                expected = expected[1:]
            if version != expected:
                raise ValueError(f"Expected version {expected!r} (from {args.expect_version!r}), found {version!r}")

        check_required_files()

        if args.check_only:
            print(f"PACKAGE CHECK OK: {PLUGIN_SLUG} {version} ({len(REQUIRED_FILES)} required files verified)")
            return 0

        output_path = Path(args.output) if args.output else (ROOT / "dist" / f"{PLUGIN_SLUG}-{version}.zip")
        if not output_path.is_absolute():
            output_path = Path.cwd() / output_path

        files = collect_plugin_files()
        if not files:
            raise ValueError(f"No files collected from {PLUGIN_DIR}")

        count, digest = build_zip(output_path, files)
        size = output_path.stat().st_size
        print(f"PACKAGED: {output_path} ({count} files, {size} bytes, sha256={digest})")
        return 0
    except ValueError as exc:
        print(f"PACKAGE ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
