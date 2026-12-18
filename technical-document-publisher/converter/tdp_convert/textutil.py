"""Small text helpers shared by every engine."""
import re
import unicodedata

GREEK_RE = re.compile(r"[Ͱ-Ͽἀ-῿]")
LATIN_RE = re.compile(r"[A-Za-z]")
WORD_RE = re.compile(r"[^\W_]+(?:['’\-][^\W_]+)*", re.UNICODE)


def nfc(s):
    return unicodedata.normalize("NFC", s or "")


def clean_ws(s):
    return re.sub(r"[ \t   ]+", " ", s or "").strip()


def detect_language(text):
    """Return ('en'|'el', mixed_flag). Majority script wins; mixed when both exceed 15%."""
    g = len(GREEK_RE.findall(text))
    l = len(LATIN_RE.findall(text))
    tot = g + l
    if tot == 0:
        return "en", False
    gr = g / tot
    mixed = 0.15 < gr < 0.85
    return ("el" if gr >= 0.5 else "en"), mixed


def fold(s):
    """Case/diacritic-insensitive form used ONLY for comparison (never for output)."""
    s = unicodedata.normalize("NFD", nfc(s)).casefold()
    s = "".join(ch for ch in s if unicodedata.category(ch) != "Mn")
    return s.replace("ς", "σ")


def tokens(s):
    """Comparable word tokens: folded, punctuation-free, hyphen-split so line-break hyphens can't cause misses."""
    out = []
    for w in WORD_RE.findall(fold(s)):
        out.extend(p for p in re.split(r"[’'\-]", w) if p)
    return out


def runs_text(runs):
    return "".join(r.get("text", "") for r in runs)


def merge_runs(runs):
    """Merge adjacent runs with identical formatting; drop empties."""
    out = []
    for r in runs:
        if not r.get("text"):
            continue
        key = (bool(r.get("bold")), bool(r.get("italic")), bool(r.get("sup")), r.get("href"))
        if out and out[-1]["_k"] == key:
            out[-1]["text"] += r["text"]
        else:
            n = dict(r)
            n["_k"] = key
            out.append(n)
    for r in out:
        r.pop("_k", None)
    return out


def strip_runs(runs):
    """Trim leading/trailing whitespace of a run list, collapse inner doubles."""
    runs = merge_runs([dict(r, text=re.sub(r"[ \t ]+", " ", r["text"])) for r in runs])
    if runs:
        runs[0]["text"] = runs[0]["text"].lstrip()
        runs[-1]["text"] = runs[-1]["text"].rstrip()
    return [r for r in runs if r["text"]]


def plain_run(text):
    return {"text": text, "bold": False, "italic": False, "sup": False, "href": None}
