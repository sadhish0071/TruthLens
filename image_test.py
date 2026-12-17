
import sys
import json
import numpy as np
import onnxruntime as ort
from pathlib import Path
from PIL import Image

BASE = Path(__file__).resolve().parent
MODEL = BASE / "models" / "image_detector" / "model.onnx"

def preprocess(path):
    image = Image.open(path).convert("RGB")

    w, h = image.size
    scale = 440 / min(w, h)
    image = image.resize(
        (round(w * scale), round(h * scale)),
        Image.Resampling.BICUBIC
    )

    w, h = image.size
    left = (w - 384) // 2
    top = (h - 384) // 2
    image = image.crop((left, top, left + 384, top + 384))

    x = np.asarray(image, dtype=np.float32) / 255.0
    mean = np.array([0.48145466, 0.4578275, 0.40821073])
    std = np.array([0.26862954, 0.26130258, 0.27577711])

    x = (x - mean) / std
    return x.transpose(2, 0, 1)[None].astype(np.float32)

try:
    if len(sys.argv) < 2:
        raise ValueError("Image path missing")

    image_path = Path(sys.argv[1])

    session = ort.InferenceSession(
        str(MODEL),
        providers=["CPUExecutionProvider"]
    )

    data = preprocess(image_path)
    output = session.run(
        ["logits"],
        {"pixel_values": data}
    )[0]

    logit = float(output[0][0])
    probability = 1 / (1 + np.exp(-logit))

    print(json.dumps({
        "success": True,
        "ai_probability": round(float(probability) * 100, 2)
    }))

except Exception as e:
    print(json.dumps({
        "success": False,
        "error": str(e)
    }))
    sys.exit(1)
