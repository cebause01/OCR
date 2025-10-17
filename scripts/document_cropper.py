#!/usr/bin/env python3
"""Detect and crop the dominant document region in an image."""
import json
import math
import os
import sys
from pathlib import Path

import cv2
import numpy as np


def error(message: str):
    print(json.dumps({"success": False, "error": message}))
    sys.exit(0)


def order_points(pts: np.ndarray) -> np.ndarray:
    rect = np.zeros((4, 2), dtype="float32")
    s = pts.sum(axis=1)
    rect[0] = pts[np.argmin(s)]  # top-left
    rect[2] = pts[np.argmax(s)]  # bottom-right
    diff = np.diff(pts, axis=1)
    rect[1] = pts[np.argmin(diff)]  # top-right
    rect[3] = pts[np.argmax(diff)]  # bottom-left
    return rect


def four_point_transform(image: np.ndarray, pts: np.ndarray) -> np.ndarray:
    rect = order_points(pts)
    (tl, tr, br, bl) = rect

    width_a = math.hypot(br[0] - bl[0], br[1] - bl[1])
    width_b = math.hypot(tr[0] - tl[0], tr[1] - tl[1])
    max_width = int(max(width_a, width_b))

    height_a = math.hypot(tr[0] - br[0], tr[1] - br[1])
    height_b = math.hypot(tl[0] - bl[0], tl[1] - bl[1])
    max_height = int(max(height_a, height_b))

    if max_width < 50 or max_height < 50:
        raise ValueError("Document too small after transform")

    dst = np.array([
        [0, 0],
        [max_width - 1, 0],
        [max_width - 1, max_height - 1],
        [0, max_height - 1],
    ], dtype="float32")

    M = cv2.getPerspectiveTransform(rect, dst)
    warped = cv2.warpPerspective(image, M, (max_width, max_height))
    return warped


def main():
    if len(sys.argv) < 3:
        error("Usage: document_cropper.py <input_path> <output_path>")

    input_path = Path(sys.argv[1])
    output_path = Path(sys.argv[2])

    if not input_path.exists():
        error(f"Image not found: {input_path}")

    image = cv2.imread(str(input_path))
    if image is None:
        error("Failed to read image")

    ratio = image.shape[0] / 500.0
    resized = cv2.resize(image, (int(image.shape[1] / ratio), 500))

    gray = cv2.cvtColor(resized, cv2.COLOR_BGR2GRAY)
    gray = cv2.GaussianBlur(gray, (5, 5), 0)
    edged = cv2.Canny(gray, 75, 200)

    contours, _ = cv2.findContours(edged.copy(), cv2.RETR_LIST, cv2.CHAIN_APPROX_SIMPLE)
    contours = sorted(contours, key=cv2.contourArea, reverse=True)[:5]

    screen_cnt = None
    for c in contours:
        peri = cv2.arcLength(c, True)
        approx = cv2.approxPolyDP(c, 0.02 * peri, True)
        if len(approx) == 4:
            screen_cnt = approx
            break

    try:
        if screen_cnt is not None:
            warped = four_point_transform(image, screen_cnt.reshape(4, 2) * ratio)
        else:
            raise ValueError("No quadrilateral contour found")
    except Exception:
        # fallback: use original
        warped = image

    output_path.parent.mkdir(parents=True, exist_ok=True)
    cv2.imwrite(str(output_path), warped)
    print(json.dumps({"success": True, "output_path": str(output_path)}))


if __name__ == "__main__":
    main()
