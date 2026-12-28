# ============================================================
# JC Fitness — Sentiment Analysis Microservice (RS-2a)
# Place in: E:\xampp\htdocs\JC\ml\sentiment_service.py
#
# Loads HuggingFace model cardiffnlp/twitter-xlm-roberta-base-sentiment
# ONCE at startup, then serves classification over local HTTP.
# Multilingual: handles English, Tagalog, and Taglish feedback.
#
# Endpoints (localhost only — never exposed to the network):
#   GET  /health   -> {"ok": true, "model_loaded": true, "emotion_model_loaded": true}
#   POST /analyze  -> body {"text": "..."}
#                     resp {"label": "Positive|Neutral|Negative", "score": 0.000-1.000,
#                           "emotion": "anger|disgust|fear|joy|neutral|sadness|surprise"|null,
#                           "emotion_score": 0.000-1.000|null}
#
# First run downloads the models (~1.1 GB sentiment + ~300 MB emotion)
# into the local HF cache, after which it works fully offline.
#
# Setup (one time):
#   pip install -r requirements.txt
# Run:
#   python sentiment_service.py        (or use start_sentiment_service.bat)
#
# ── Emotion detection (Feedback Intelligence enhancement) ──────────
# The emotion fields come from a SECOND, independent HF model loaded
# alongside the sentiment model above — the sentiment model/endpoint
# behavior is completely unchanged; this is additive only. Known
# limitation: the emotion model is English-only, so emotion labels on
# Tagalog/Taglish feedback will be materially less reliable than the
# sentiment label (which uses a multilingual model). No comparably
# sized multilingual emotion model exists, so this is documented
# rather than solved. If the emotion model fails to load or a single
# inference fails, /analyze still returns a full, valid sentiment
# result with emotion/emotion_score simply set to null — a broken
# emotion model can never break sentiment analysis.
# ============================================================

try:
    from flask import Flask, request, jsonify  # type: ignore[import-not-found]
except ImportError as exc:
    raise RuntimeError(
        "Missing 'flask' dependency. Install the project requirements first: "
        "pip install -r requirements.txt"
    ) from exc

MODEL_NAME = "cardiffnlp/twitter-xlm-roberta-base-sentiment"
HOST = "127.0.0.1"   # localhost ONLY — do not change to 0.0.0.0
PORT = 5001

app = Flask(__name__)

print("[sentiment] Loading model (first run downloads ~1.1 GB)...")
try:
    from transformers import pipeline  # type: ignore[import-not-found]
except ImportError as exc:
    raise RuntimeError(
        "Missing 'transformers' dependency. Install the project requirements first: "
        "pip install -r requirements.txt"
    ) from exc

classifier = pipeline(
    "sentiment-analysis",
    model=MODEL_NAME,
    tokenizer=MODEL_NAME,
    truncation=True,
    max_length=512,
)
print("[sentiment] Model loaded. Service ready on http://%s:%d" % (HOST, PORT))

# The model outputs lowercase labels: positive / neutral / negative.
# DB enum is capitalized — map here so PHP writes it verbatim.
# Defensive: some transformers versions surface raw ids (LABEL_0/1/2)
# instead of names; for this model 0=negative, 1=neutral, 2=positive.
LABEL_MAP = {
    "positive": "Positive",
    "neutral":  "Neutral",
    "negative": "Negative",
    "label_2":  "Positive",
    "label_1":  "Neutral",
    "label_0":  "Negative",
}

# ── Emotion pipeline (additive — see header comment) ────────────────
EMOTION_MODEL_NAME = "j-hartmann/emotion-english-distilroberta-base"
EMOTION_LABELS = {"anger", "disgust", "fear", "joy", "neutral", "sadness", "surprise"}

print("[emotion] Loading emotion model (first run downloads ~300 MB)...")
try:
    emotion_classifier = pipeline(
        "text-classification",
        model=EMOTION_MODEL_NAME,
        tokenizer=EMOTION_MODEL_NAME,
        truncation=True,
        max_length=512,
    )
    print("[emotion] Model loaded.")
except Exception as e:  # a failed emotion model must never block sentiment analysis
    print("[emotion] Failed to load — emotion fields will be null:", e)
    emotion_classifier = None


def _classify_emotion(text):
    """Returns (label, score) or (None, None). Never raises."""
    if emotion_classifier is None:
        return None, None
    try:
        result = emotion_classifier(text)[0]
        # Defensive: some transformers/pipeline configs return a single dict,
        # others a list of per-label dicts (top_k style) — handle both.
        if isinstance(result, list):
            result = result[0]
        label = str(result.get("label", "")).lower()
        if label not in EMOTION_LABELS:
            return None, None
        return label, round(float(result.get("score", 0.0)), 3)
    except Exception as e:
        print("[emotion] inference failed:", e)
        return None, None


@app.get("/health")
def health():
    return jsonify({
        "ok": True,
        "model_loaded": classifier is not None,
        "emotion_model_loaded": emotion_classifier is not None,
    })


@app.post("/analyze")
def analyze():
    data = request.get_json(silent=True) or {}
    text = (data.get("text") or "").strip()

    if not text:
        # Empty feedback is defined as Neutral with no confidence score.
        return jsonify({"label": "Neutral", "score": None, "emotion": None, "emotion_score": None})

    try:
        result = classifier(text)[0]  # {'label': 'positive', 'score': 0.9876}
        label = LABEL_MAP.get(str(result.get("label", "")).lower(), "Neutral")
        score = round(float(result.get("score", 0.0)), 3)
    except Exception as e:  # never let one bad input kill the service
        return jsonify({"error": str(e)}), 500

    emotion, emotion_score = _classify_emotion(text)
    return jsonify({"label": label, "score": score, "emotion": emotion, "emotion_score": emotion_score})


if __name__ == "__main__":
    # Prefer waitress (a production WSGI server, threaded, Windows-friendly).
    # Flask's built-in server is a development server — fine as a fallback
    # for a demo, but waitress handles concurrent requests properly
    # (member submit + batch job + PM health check can overlap).
    try:
        from waitress import serve  # type: ignore[import-not-found]
        print("[sentiment] Serving via waitress (production WSGI).")
        serve(app, host=HOST, port=PORT, threads=4)
    except ImportError:
        print("[sentiment] waitress not installed — falling back to Flask dev server.")
        app.run(host=HOST, port=PORT, threaded=True)