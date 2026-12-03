import os
import google.generativeai as genai
from dotenv import load_dotenv

load_dotenv()

_api_key = os.getenv("GEMINI_API_KEY") or os.getenv("GOOGLE_API_KEY") or ""
if _api_key:
    genai.configure(api_key=_api_key)

DEFAULT_MODEL_CHAIN = [
    "gemini-2.5-flash",
    "gemini-3.5-flash",
    "gemini-3.1-flash-lite",
    "gemini-flash-latest",
]


def get_model_chain() -> list[str]:
    """Build deduplicated priority list of Gemini models starting with GEMINI_MODEL env."""
    env_model = (os.getenv("GEMINI_MODEL") or "").strip()
    chain = []
    for name in ([env_model] if env_model else []) + DEFAULT_MODEL_CHAIN:
        if name and name not in chain:
            chain.append(name)
    return chain


def generate_content_with_fallback(contents, generation_config=None):
    """Call Gemini generate_content with automatic fallback across available models."""
    last_error = None
    for model_name in get_model_chain():
        try:
            model = genai.GenerativeModel(model_name)
            kwargs = {}
            if generation_config:
                kwargs["generation_config"] = generation_config
            response = model.generate_content(contents, **kwargs)
            return response, model_name
        except Exception as exc:
            last_error = exc
            print(f"[Gemini Fallback] Model '{model_name}' failed: {exc}", flush=True)
            continue

    raise RuntimeError(f"Semua model Gemini gagal dipanggil. Error terakhir: {last_error}")
