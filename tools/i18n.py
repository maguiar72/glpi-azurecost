#!/usr/bin/env python3
"""Translation helper (no gettext tools needed).

  python3 tools/i18n.py          extracts the strings of the plugin to locales/azurecost.pot,
                                 adds the new ones to every locales/*.po (empty msgstr) and
                                 compiles each .po to .mo; lists what is still untranslated.

Strings are the ones written as __('text', 'azurecost') in PHP and Twig files.
"""
import ast
import glob
import os
import re
import struct
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PATTERN = re.compile(r"""__\(\s*('(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*")\s*,\s*(?:'azurecost'|"azurecost"|\$d)\s*\)""")


def unquote(lit):
    if lit[0] == "'":
        return lit[1:-1].replace("\\'", "'").replace("\\\\", "\\")
    return ast.literal_eval(lit)


def extract():
    found = {}
    for pat in ("*.php", "src/**/*.php", "front/*.php", "ajax/*.php", "templates/*.twig"):
        for path in sorted(glob.glob(os.path.join(ROOT, pat), recursive=True)):
            text = open(path, encoding="utf-8").read()
            for m in PATTERN.finditer(text):
                found.setdefault(unquote(m.group(1)), []).append(os.path.relpath(path, ROOT))
    return found


def esc(s):
    return s.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n")


def read_po(path):
    entries, msgid, msgstr, cur = {}, None, None, None
    if not os.path.exists(path):
        return entries
    for line in open(path, encoding="utf-8"):
        line = line.rstrip("\n")
        if line.startswith("msgid "):
            if msgid is not None:
                entries[msgid] = msgstr or ""
            msgid, msgstr, cur = ast.literal_eval(line[6:]), "", "id"
        elif line.startswith("msgstr "):
            msgstr, cur = ast.literal_eval(line[7:]), "str"
        elif line.startswith('"'):
            if cur == "id":
                msgid += ast.literal_eval(line)
            elif cur == "str":
                msgstr += ast.literal_eval(line)
    if msgid is not None:
        entries[msgid] = msgstr or ""
    return entries


def write_po(path, lang, ids, old):
    header = ("Project-Id-Version: azurecost\\nLanguage: %s\\nMIME-Version: 1.0\\n"
              "Content-Type: text/plain; charset=UTF-8\\nContent-Transfer-Encoding: 8bit\\n" % lang)
    with open(path, "w", encoding="utf-8") as f:
        f.write('msgid ""\nmsgstr "%s"\n' % header)
        for i in sorted(ids):
            f.write('\n#: %s\nmsgid "%s"\nmsgstr "%s"\n' % (" ".join(sorted(set(ids[i]))), esc(i), esc(old.get(i, ""))))


def write_mo(path, lang, entries):
    items = {"": "Language: %s\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n" % lang}
    items.update({k: v for k, v in entries.items() if k and v})
    keys = sorted(items)
    ids = [k.encode("utf-8") for k in keys]
    strs = [items[k].encode("utf-8") for k in keys]
    n = len(keys)
    off_ids, off_strs = 28, 28 + 8 * n
    pos = off_strs + 8 * n
    tab_ids, tab_strs, blob = [], [], b""
    for b in ids:
        tab_ids.append((len(b), pos + len(blob)))
        blob += b + b"\0"
    for b in strs:
        tab_strs.append((len(b), pos + len(blob)))
        blob += b + b"\0"
    with open(path, "wb") as f:
        f.write(struct.pack("<Iiiiiii", 0x950412DE, 0, n, off_ids, off_strs, 0, 0))
        for length, offset in tab_ids + tab_strs:
            f.write(struct.pack("<ii", length, offset))
        f.write(blob)


def main():
    ids = extract()
    loc = os.path.join(ROOT, "locales")
    write_po(os.path.join(loc, "azurecost.pot"), "", ids, {})
    print("%d strings extracted" % len(ids))
    # English files are identity translations. They must exist: without the user's language file GLPI
    # falls back to the default language of the instance, and an English user would get the labels
    # in that language while numbers and dates still follow English.
    for lang in ("en_GB", "en_US"):
        write_po(os.path.join(loc, lang + ".po"), lang, ids, {i: i for i in ids})
    status = 0
    for po in sorted(glob.glob(os.path.join(loc, "*.po"))):
        lang = os.path.splitext(os.path.basename(po))[0]
        old = read_po(po)
        write_po(po, lang, ids, old)
        current = {i: old.get(i, "") for i in ids}
        write_mo(po[:-3] + ".mo", lang, current)
        missing = [i for i in ids if not current[i]]
        print("%s: %d translated, %d missing" % (lang, len(ids) - len(missing), len(missing)))
        for i in missing:
            print("   missing: %s" % i[:100])
        status |= 1 if missing else 0
    return status


if __name__ == "__main__":
    sys.exit(main())
