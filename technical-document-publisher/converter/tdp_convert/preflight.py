"""Static, non-rendering PDF inspection. Rejects hostile or unusable files before any heavy engine runs."""
import hashlib
import re

from pypdf import PdfReader
from pypdf.errors import PdfReadError

DANGEROUS_KEYS = (b"/Launch", b"/JavaScript", b"/JS", b"/EmbeddedFile", b"/RichMedia", b"/XFA", b"/SubmitForm", b"/ImportData")


class PreflightError(Exception):
    def __init__(self, code, message):
        super().__init__(message)
        self.code = code
        self.message = message


def sha256_file(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def inspect(path, max_pages=500, max_bytes=100 * 1024 * 1024):
    import os
    size = os.path.getsize(path)
    if size == 0:
        raise PreflightError("EMPTY_FILE", "The file is empty.")
    if size > max_bytes:
        raise PreflightError("FILE_TOO_LARGE", "The file exceeds the configured size limit.")
    with open(path, "rb") as f:
        head = f.read(1024)
    if not head.lstrip(b"\x00\t\r\n ").startswith(b"%PDF-") or head.find(b"%PDF-") != 0:
        raise PreflightError("NOT_A_PDF", "The file does not start with a PDF header.")
    try:
        reader = PdfReader(path, strict=False)
        if reader.is_encrypted:
            # an empty user password is still "encrypted"; refuse to process rather than silently decrypt
            raise PreflightError("ENCRYPTED", "Encrypted PDFs are not supported. Remove the password and retry.")
        pages = len(reader.pages)
        meta = reader.metadata or {}
        pdf_title = str(meta.get("/Title") or "").strip() or None
    except PreflightError:
        raise
    except (PdfReadError, ValueError, KeyError, TypeError, OSError, RecursionError) as e:
        raise PreflightError("CORRUPT_PDF", "The PDF structure is damaged or incomplete: %s" % type(e).__name__)
    if pages < 1:
        raise PreflightError("NO_PAGES", "The PDF contains no pages.")
    if pages > max_pages:
        raise PreflightError("TOO_MANY_PAGES", "The PDF has %d pages; the limit is %d." % (pages, max_pages))
    # Scan raw bytes for active content markers (cheap, conservative; object streams are decoded by pypdf below).
    found = set()
    with open(path, "rb") as f:
        raw = f.read()
    # Scan only the *structure*: stream bodies (images, fonts, page content) are binary and can contain any byte
    # sequence by chance - a 25 MB photographic PDF otherwise matches "/JS" at random (false positive found by the
    # RC2 corpus). Dictionaries - where an action key must live to be effective - are outside stream bodies.
    structure = re.sub(rb"stream\r?\n.*?endstream", b"stream endstream", raw, flags=re.S)
    del raw
    for k in DANGEROUS_KEYS:
        if re.search(re.escape(k) + rb"(?![A-Za-z])", structure):
            found.add(k.decode())
    # Compressed object streams hide dictionaries from the byte scan: inspect every parsed object's keys as well.
    bad = {k.decode() for k in DANGEROUS_KEYS}
    try:
        nobj = int(reader.trailer.get("/Size", 0))
        from pypdf.generic import IndirectObject
        for n in range(1, min(nobj, 200000)):
            try:
                o = reader.get_object(IndirectObject(n, 0, reader))
            except Exception:
                continue
            if hasattr(o, "keys") and not hasattr(o, "get_data"):
                found.update(bad.intersection(str(x) for x in o.keys()))
    except Exception:
        pass
    try:
        root = reader.trailer["/Root"]
        names = root.get("/Names")
        if names is not None and "/JavaScript" in names.get_object():
            found.add("/JavaScript")
        if "/OpenAction" in root:
            oa = root["/OpenAction"]
            oa = oa.get_object() if hasattr(oa, "get_object") else oa
            if hasattr(oa, "get") and oa.get("/S") in ("/JavaScript", "/Launch"):
                found.add(str(oa.get("/S")))
    except Exception:
        pass
    if found:
        raise PreflightError("ACTIVE_CONTENT", "The PDF contains active or embedded content (%s) and was rejected." % ", ".join(sorted(found)))
    return {"pages": pages, "bytes": size, "pdf_title": pdf_title, "sha256": sha256_file(path)}
