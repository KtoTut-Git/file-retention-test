#!/usr/bin/env python3
import json, sys, os, datetime

data = json.load(sys.stdin)
prompt = data.get("prompt", "")
root = os.environ.get("CLAUDE_PROJECT_DIR") or data.get("cwd") or "."
path = os.path.join(root, "docs", "prompts-raw.md")
os.makedirs(os.path.dirname(path), exist_ok=True)
stamp = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
with open(path, "a", encoding="utf-8") as f:
    f.write("\n## " + stamp + "\n\n" + prompt.rstrip() + "\n")
