"""Command line entry point: python -m tdp_convert.cli {inspect|convert|status}"""
import argparse
import json
import sys

from . import limits
from .convert import ConvertError, convert, engine_status


def main(argv=None):
    ap = argparse.ArgumentParser(prog="tdp_convert")
    sub = ap.add_subparsers(dest="cmd", required=True)
    sub.add_parser("status")
    i = sub.add_parser("inspect")
    i.add_argument("--input", required=True)
    i.add_argument("--max-pages", type=int, default=500)
    i.add_argument("--max-bytes", type=int, default=100 * 1024 * 1024)
    c = sub.add_parser("convert")
    c.add_argument("--input", required=True)
    c.add_argument("--output-dir", required=True)
    c.add_argument("--language", default="auto", choices=["auto", "en", "el"])
    c.add_argument("--engine", default="auto", choices=["auto", "docling", "native"])
    c.add_argument("--ocr", default="off", choices=["auto", "off"])
    c.add_argument("--max-pages", type=int, default=500)
    c.add_argument("--max-bytes", type=int, default=100 * 1024 * 1024)
    c.add_argument("--memory-mb", type=int, default=12288)
    c.add_argument("--cpu-seconds", type=int, default=900)
    a = ap.parse_args(argv)
    if a.cmd == "status":
        print(json.dumps(engine_status()))
        return 0
    if a.cmd == "inspect":
        from . import preflight
        limits.apply(memory_mb=1024, cpu_seconds=60)
        try:
            r = preflight.inspect(a.input, max_pages=a.max_pages, max_bytes=a.max_bytes)
        except preflight.PreflightError as e:
            print(json.dumps({"ok": False, "code": e.code, "message": e.message}))
            return 2
        except Exception as e:
            print(json.dumps({"ok": False, "code": "INTERNAL_ERROR", "message": type(e).__name__}))
            return 4
        print(json.dumps(dict(r, ok=True)))
        return 0
    # Only the legacy native engine can run under a hard address-space limit; torch/docling needs more headroom.
    limits.apply(memory_mb=a.memory_mb, cpu_seconds=a.cpu_seconds)
    try:
        ir = convert(a.input, a.output_dir, {"language": a.language, "engine": a.engine, "ocr": a.ocr,
                                             "max_pages": a.max_pages, "max_bytes": a.max_bytes})
    except ConvertError as e:
        print(json.dumps({"ok": False, "code": e.code, "message": e.message, "retryable": e.retryable}))
        return 2
    except MemoryError:
        print(json.dumps({"ok": False, "code": "MEMORY_LIMIT", "message": "The conversion exceeded its memory limit.", "retryable": False}))
        return 3
    except Exception as e:  # unexpected: report class only, never partial output
        print(json.dumps({"ok": False, "code": "INTERNAL_ERROR", "message": "Unexpected converter error: %s: %s" % (type(e).__name__, str(e)[:200]), "retryable": True}))
        return 4
    print(json.dumps({"ok": True, "summary": ir["summary"], "engine": ir["generator"]["engine"], "coverage": (ir.get("verification") or {}).get("coverage")}))
    return 0


if __name__ == "__main__":
    sys.exit(main())
