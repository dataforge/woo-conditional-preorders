#!/usr/bin/env python3
"""Build a WordPress plugin release zip with forward-slash entry paths."""
import os
import sys
import zipfile


if len(sys.argv) < 3:
    print("usage: build_plugin.py <slug> <src-dir> [out-zip]")
    sys.exit(1)

slug = sys.argv[1]
src = os.path.abspath(sys.argv[2])
out = sys.argv[3] if len(sys.argv) > 3 else f"{slug}.zip"

exclude_dirs = {".git", ".github", ".claude", "node_modules", "_zips", "_reference", "tests"}
exclude_files = {".gitignore", ".gitattributes", "CLAUDE.md"}
exclude_suffixes = (".bak", ".backup")

with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as zf:
    for root, dirs, files in os.walk(src):
        dirs[:] = [d for d in dirs if d not in exclude_dirs and not d.endswith(exclude_suffixes)]
        for filename in files:
            if filename in exclude_files or filename.endswith(exclude_suffixes):
                continue

            full = os.path.join(root, filename)
            rel = os.path.relpath(full, src).replace(os.sep, "/")
            arc = f"{slug}/{rel}"
            zf.write(full, arc)
            print(arc)

print(f"SIZE {os.path.getsize(out)}")
