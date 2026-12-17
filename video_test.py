
import sys
import json
import cv2
import numpy as np
import onnxruntime as ort

from pathlib import Path
from PIL import Image

BASE = Path(__file__).resolve().parent
MODEL = BASE / "models" / "image_detector" / "model.onnx"

def preprocess(image):
    image = image.convert("RGB")

    w, h = image.size
    scale = 440 / min(w, h)

    image = image.resize(
        (round(w * scale), round(h * scale)),
        Image.Resampling.BICUBIC
    )

    w, h = image.size

    left = (w - 384) // 2
    top = (h - 384) // 2

    image = image.crop(
        (left, top, left + 384, top + 384)
    )

    x = np.asarray(image, dtype=np.float32) / 255.0

    mean = np.array([0.48145466, 0.4578275, 0.40821073])
    std = np.array([0.26862954, 0.26130258, 0.27577711])

    x = (x - mean) / std

    return x.transpose(2, 0, 1)[None].astype(np.float32)


try:

    if len(sys.argv) < 2:
        raise ValueError("Video path missing")

    video_path = sys.argv[1]

    session = ort.InferenceSession(
        str(MODEL),
        providers=["CPUExecutionProvider"]
    )

    cap = cv2.VideoCapture(video_path)

    if not cap.isOpened():
        raise ValueError("Cannot open video")

    total_frames = int(cap.get(cv2.CAP_PROP_FRAME_COUNT))

    if total_frames <= 0:
        raise ValueError("Invalid video")

    sample_count = min(5, total_frames)

    positions = np.linspace(
        0, total_frames - 1, sample_count, dtype=int
    )

    scores = []

    for position in positions:

        cap.set(cv2.CAP_PROP_POS_FRAMES, int(position))

        success, frame = cap.read()

        if not success:
            continue

        rgb = cv2.cvtColor(frame, cv2.COLOR_BGR2RGB)

        pil_image = Image.fromarray(rgb)

        data = preprocess(pil_image)

        output = session.run(
            ["logits"],
            {"pixel_values": data}
        )[0]

        logit = float(output[0][0])

        probability = 1 / (1 + np.exp(-logit))

        scores.append(probability * 100)

    cap.release()

    if not scores:
        raise ValueError("No video frames analyzed")

    average = float(np.mean(scores))

    if average >= 65:
        result = "Likely AI-generated"
    elif average <= 35:
        result = "Likely authentic"
    else:
        result = "Inconclusive"

    print(json.dumps({
        "success": True,
        "ai_probability": round(average, 2),
        "frames_analyzed": len(scores),
        "result": result
    }))

except Exception as e:

    print(json.dumps({
        "success": False,
        "error": str(e)
    }))

    sys.exit(1)
