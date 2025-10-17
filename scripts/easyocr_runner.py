#!/usr/bin/env python3
"""Run EasyOCR on an image and print JSON with text and word boxes."""
import json
import sys
from pathlib import Path

try:
    import easyocr
except ImportError as exc:
    raise SystemExit(json.dumps({"error": f"easyocr not installed: {exc}"}))

if len(sys.argv) < 2:
    raise SystemExit(json.dumps({"error": "Usage: easyocr_runner.py <image_path> [lang1,lang2,...]"}))

image_path = Path(sys.argv[1])
if not image_path.exists():
    raise SystemExit(json.dumps({"error": f"Image not found: {image_path}"}))

langs = ["en"]
if len(sys.argv) >= 3 and sys.argv[2].strip():
    langs = [lang.strip() for lang in sys.argv[2].split(",") if lang.strip()]

reader = easyocr.Reader(langs, gpu=False)
results = reader.readtext(str(image_path), detail=1, paragraph=False)

items = []
texts = []
for bbox, text, conf in results:
    if not text:
        continue
    xs = [point[0] for point in bbox]
    ys = [point[1] for point in bbox]
    left = min(xs)
    top = min(ys)
    right = max(xs)
    bottom = max(ys)
    items.append({
        "text": text,
        "confidence": float(conf),
        "left": float(left),
        "top": float(top),
        "right": float(right),
        "bottom": float(bottom),
        "bbox": bbox,
    })
    texts.append(text)

output = {
    "text": "\n".join(texts),
    "items": items,
}

def _json_default(obj):
    try:
        return float(obj)
    except Exception:
        return str(obj)

print(json.dumps(output, default=_json_default))
