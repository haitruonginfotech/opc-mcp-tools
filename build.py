"""Builds dist/opc-mcp-tools.ocmod.zip (OpenCart 3 Extension Installer package: everything under upload/).

usage: python build.py
"""
import os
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
