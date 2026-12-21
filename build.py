"""Builds dist/opc-mcp-tools.ocmod.zip (OpenCart 3 Extension Installer package: everything under upload/).

Local runs also copy it to AI/Revisions/opc-mcp-tools-<version>.ocmod.zip for testing (git-ignored).

usage: python build.py
"""
import os
import re
import shutil
import zipfile

ROOT = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(ROOT, "dist", "opc-mcp-tools.ocmod.zip")

os.makedirs(os.path.dirname(OUT), exist_ok=True)
count = 0

with zipfile.ZipFile(OUT, "w", zipfile.ZIP_DEFLATED) as z:
    for root, dirs, names in os.walk(os.path.join(ROOT, "upload")):
        dirs.sort()
        for name in sorted(names):
            path = os.path.join(root, name)
            z.write(path, os.path.relpath(path, ROOT).replace(os.sep, "/"))
            count += 1

print(count, "files ->", OUT)

if not os.environ.get("GITHUB_ACTIONS"):
    with open(os.path.join(ROOT, "upload", "system", "library", "opcmcp", "server.php"), encoding="utf-8") as f:
        version = re.search(r"const VERSION = '([^']+)'", f.read()).group(1)
    copy = os.path.join(ROOT, "AI", "Revisions", "opc-mcp-tools-%s.ocmod.zip" % version)
    os.makedirs(os.path.dirname(copy), exist_ok=True)
    shutil.copyfile(OUT, copy)
    print("test copy ->", copy)
