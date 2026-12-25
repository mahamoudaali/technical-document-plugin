/* Technical Document Publisher: generated from browser-converter/src. Edit the source, then run "npm run build" there. */

// src/util.js
var ConversionError = class extends Error {
  constructor(code, detail = "") {
    super(detail || code);
    this.name = "ConversionError";
    this.code = code;
  }
};
var GREEK = /[\u0370-\u03ff\u1f00-\u1fff]/;
var GREEK_G = /[\u0370-\u03ff\u1f00-\u1fff]/g;
var LATIN_G = /[A-Za-z]/g;
var cleanWs = (s) => (s || "").replace(/[\s\u00a0\u2000-\u200b\u202f\u3000]+/g, " ").trim();
function cleanText(s) {
  return (s || "").replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f\ufffe\uffff]/g, "").replace(/[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]/g, "�").replace(/[\t\n\r]/g, " ").replace(/\u00ad/g, "").normalize("NFC");
}
function fixGreekMu(s) {
  return s.replace(/\u00b5/g, (m, i) => GREEK.test(s[i - 1] || "") || GREEK.test(s[i + 1] || "") ? "μ" : m);
}
function detectLanguage(text) {
  const g = (text.match(GREEK_G) || []).length;
  const l = (text.match(LATIN_G) || []).length;
  const r = g + l ? g / (g + l) : 0;
  return { lang: r >= 0.5 ? "el" : "en", mixed: r > 0.15 && r < 0.85 };
}
function fold(s) {
  return (s || "").normalize("NFD").replace(/\p{Mn}/gu, "").toLowerCase().replace(/ς/g, "σ");
}
var tokens = (s) => fold(s).match(/[\p{L}\p{N}]+/gu) || [];
var furnitureKey = (s) => fold(cleanWs(s)).replace(/\d+/g, "#");
var runsText = (runs) => (runs || []).map((r) => r.text).join("");
var run = (text, o = {}) => ({ text, bold: !!o.bold, italic: !!o.italic, sup: !!o.sup, href: o.href || null });
var sameFormat = (a, b) => a.bold === b.bold && a.italic === b.italic && a.sup === b.sup && a.href === b.href;
function tidyRuns(runs) {
  const out = [];
  for (const r of runs) {
    if (!r.text) {
      continue;
    }
    const last = out[out.length - 1];
    if (last && (sameFormat(last, r) || !r.text.trim() && !last.sup && !last.href)) {
      last.text += r.text;
    } else {
      out.push({ ...r });
    }
  }
  const merged = [];
  for (const r of out) {
    const last = merged[merged.length - 1];
    if (last && sameFormat(last, r)) {
      last.text += r.text;
    } else {
      merged.push(r);
    }
  }
  let open = true;
  for (const r of merged) {
    r.text = r.text.replace(/[ \u00a0]+/g, " ");
    if (open) {
      r.text = r.text.replace(/^ /, "");
    }
    if (r.text) {
      open = r.text.endsWith(" ");
    }
  }
  const kept = merged.filter((r) => r.text);
  while (kept.length) {
    const last = kept[kept.length - 1];
    last.text = last.text.replace(/ $/, "");
    if (last.text) {
      break;
    }
    kept.pop();
  }
  return kept;
}
function dropChars(runs, n) {
  const out = [];
  for (const r of runs) {
    if (n >= r.text.length) {
      n -= r.text.length;
    } else {
      out.push({ ...r, text: r.text.slice(n) });
      n = 0;
    }
  }
  return tidyRuns(out);
}
function mode(values, weight = () => 1) {
  const m = /* @__PURE__ */ new Map();
  values.forEach((v) => m.set(v.key ?? v, (m.get(v.key ?? v) || 0) + weight(v)));
  return [...m].sort((a, b) => b[1] - a[1])[0]?.[0];
}
var median = (a) => a.length ? [...a].sort((x, y) => x - y)[a.length >> 1] : 0;
var SAFE_HREF = /^(https?:\/\/|mailto:|tel:)/i;

// src/extract.js
var multiply = (a, b) => [
  a[0] * b[0] + a[2] * b[1],
  a[1] * b[0] + a[3] * b[1],
  a[0] * b[2] + a[2] * b[3],
  a[1] * b[2] + a[3] * b[3],
  a[0] * b[4] + a[2] * b[5] + a[4],
  a[1] * b[4] + a[3] * b[5] + a[5]
];
var point = (m, x, y) => [m[0] * x + m[2] * y + m[4], m[1] * x + m[3] * y + m[5]];
function boxOf(m, xs, ys) {
  const p = xs.map((x, i) => point(m, x, ys[i]));
  return {
    x0: Math.min(...p.map((q) => q[0])),
    y0: Math.min(...p.map((q) => q[1])),
    x1: Math.max(...p.map((q) => q[0])),
    y1: Math.max(...p.map((q) => q[1]))
  };
}
function readGraphics(ops, OPS, base) {
  const shapes = [];
  const images = [];
  const stack = [];
  let ctm = base;
  let fill = "#000000";
  const FILL = /* @__PURE__ */ new Set([OPS.fill, OPS.eoFill, OPS.fillStroke, OPS.eoFillStroke, OPS.closeFillStroke, OPS.closeEOFillStroke]);
  const STROKE = /* @__PURE__ */ new Set([OPS.stroke, OPS.closeStroke, OPS.fillStroke, OPS.eoFillStroke, OPS.closeFillStroke, OPS.closeEOFillStroke]);
  for (let i = 0; i < ops.fnArray.length; i++) {
    const fn = ops.fnArray[i];
    const a = ops.argsArray[i];
    if (fn === OPS.save) {
      stack.push([ctm, fill]);
    } else if (fn === OPS.restore) {
      if (stack.length) {
        [ctm, fill] = stack.pop();
      }
    } else if (fn === OPS.transform) {
      ctm = multiply(ctm, a);
    } else if (fn === OPS.paintFormXObjectBegin) {
      stack.push([ctm, fill]);
      if (a[0]) {
        ctm = multiply(ctm, a[0]);
      }
    } else if (fn === OPS.paintFormXObjectEnd) {
      if (stack.length) {
        [ctm, fill] = stack.pop();
      }
    } else if (fn === OPS.setFillRGBColor) {
      fill = String(a[0]);
    } else if (fn === OPS.constructPath) {
      const filled = FILL.has(a[0]);
      const stroked = STROKE.has(a[0]);
      const data = a[1]?.[0];
      if (!filled && !stroked || !data?.length) {
        continue;
      }
      let xs = [], ys = [], curved = false;
      const flush = () => {
        if (xs.length > 1 && !curved) {
          shapes.push({ ...boxOf(ctm, xs, ys), color: filled ? fill : null, filled, stroked });
        }
        xs = [];
        ys = [];
        curved = false;
      };
      for (let k = 0; k < data.length; ) {
        const op = data[k++];
        if (op === 0) {
          flush();
        }
        if (op <= 1) {
          xs.push(data[k]);
          ys.push(data[k + 1]);
          k += 2;
        } else if (op === 2) {
          curved = true;
          k += 6;
        } else if (op === 3) {
          curved = true;
          k += 4;
        } else if (op !== 4) {
          break;
        }
      }
      flush();
    } else if (fn === OPS.paintImageXObject || fn === OPS.paintInlineImageXObject || fn === OPS.paintImageMaskXObject) {
      images.push(boxOf(ctm, [0, 1, 0, 1], [0, 0, 1, 1]));
    }
  }
  return { shapes, images };
}
function readTags(tree) {
  const map = /* @__PURE__ */ new Map();
  let table = 0;
  const walk = (node, ctx) => {
    if (node.type === "content") {
      map.set(node.id, ctx);
      return;
    }
    const role = node.role || "";
    let next = ctx;
    if (/^(H\d?|Title)$/.test(role)) {
      next = { ...ctx, heading: role };
    } else if (role === "Table" && !ctx.table) {
      next = { ...ctx, table: { id: ++table, row: -1, col: -1 } };
    } else if (role === "TR" && ctx.table) {
      ctx.table.row++;
      ctx.table.col = -1;
    } else if ((role === "TD" || role === "TH") && ctx.table) {
      ctx.table.col++;
      next = { ...ctx, cell: { table: ctx.table.id, row: ctx.table.row, col: ctx.table.col, th: role === "TH" } };
    } else if (role === "Note") {
      next = { ...ctx, note: true };
    } else if (role === "LI") {
      next = { ...ctx, item: { label: false, printed: false }, inLabel: false };
    } else if (role === "Lbl" && ctx.item) {
      ctx.item.label = true;
      next = { ...ctx, inLabel: true };
    }
    (node.children || []).forEach((c) => walk(c, next));
  };
  if (tree) {
    walk(tree, {});
  }
  return map;
}
var BOLD = /bold|black|heavy|demi|semibd/i;
var ITALIC = /italic|oblique/i;
function readItems(content, page, base, tags, links) {
  const items = [];
  const stack = [];
  let rotated = 0;
  for (const it of content.items) {
    if (it.type) {
      if (it.type.startsWith("begin")) {
        stack.push({ id: it.id || null, tag: it.tag });
      } else if (it.type === "endMarkedContent") {
        stack.pop();
      }
      continue;
    }
    const text = fixGreekMu(cleanText(it.str));
    if (!text) {
      continue;
    }
    const m = multiply(base, it.transform);
    const size = Math.hypot(m[2], m[3]) || Math.hypot(m[0], m[1]);
    if (!(size > 0.5) || !text.trim() && !it.width) {
      continue;
    }
    const upright = Math.abs(m[1]) < 0.2 * Math.abs(m[0]) && m[0] > 0;
    if (!upright && text.trim()) {
      rotated++;
    }
    let name;
    try {
      name = page.commonObjs.get(it.fontName)?.name || "";
    } catch {
      name = "";
    }
    const owner = [...stack].reverse().find((s) => s.id && tags.has(s.id));
    const tag = owner ? tags.get(owner.id) : null;
    if (tag?.inLabel && text.trim()) {
      tag.item.printed = true;
    }
    const w = it.width;
    const x0 = m[4], y = m[5];
    const box = upright ? { x0, x1: x0 + w, y0: y - 0.8 * size, y1: y + 0.2 * size } : { x0: Math.min(x0, x0 + m[0] / size * w), x1: Math.max(x0 + 0.2 * size, x0 + m[0] / size * w), y0: Math.min(y, y + m[1] / size * w), y1: Math.max(y, y + m[1] / size * w) };
    const cx = (box.x0 + box.x1) / 2, cy = (box.y0 + box.y1) / 2;
    const link = links.find((l) => cx >= l.x0 - 1 && cx <= l.x1 + 1 && cy >= l.y0 - 2 && cy <= l.y1 + 2);
    items.push({
      text,
      ...box,
      base: y,
      size,
      upright,
      bold: BOLD.test(name),
      italic: ITALIC.test(name),
      href: link ? link.url : null,
      artifact: stack.some((s) => s.tag === "Artifact"),
      tag
    });
  }
  return { items, rotated };
}
function readLinks(annotations, base) {
  return annotations.filter((a) => a.subtype === "Link" && SAFE_HREF.test(a.url || a.unsafeUrl || "")).map((a) => ({ url: a.url || a.unsafeUrl, ...boxOf(base, [a.rect[0], a.rect[2]], [a.rect[1], a.rect[3]]) }));
}
function mergeBoxes(boxes, gap = 2) {
  const out = boxes.map((b) => ({ ...b }));
  for (let changed = true; changed; ) {
    changed = false;
    for (let i = 0; i < out.length && !changed; i++) {
      for (let j = i + 1; j < out.length; j++) {
        const a = out[i], b = out[j];
        if (a.x0 <= b.x1 + gap && b.x0 <= a.x1 + gap && a.y0 <= b.y1 + gap && b.y0 <= a.y1 + gap) {
          out[i] = { x0: Math.min(a.x0, b.x0), y0: Math.min(a.y0, b.y0), x1: Math.max(a.x1, b.x1), y1: Math.max(a.y1, b.y1) };
          out.splice(j, 1);
          changed = true;
          break;
        }
      }
    }
  }
  return out;
}
async function readOutline(doc) {
  const out = [];
  const walk = async (nodes, level) => {
    for (const n of nodes || []) {
      if (out.length >= 2e3) {
        return;
      }
      let page;
      try {
        const dest = typeof n.dest === "string" ? await doc.getDestination(n.dest) : n.dest;
        page = dest?.[0] && typeof dest[0] === "object" ? await doc.getPageIndex(dest[0]) + 1 : null;
      } catch {
        page = null;
      }
      out.push({ title: cleanText(n.title), level, page });
      await walk(n.items, level + 1);
    }
  };
  await walk(await doc.getOutline(), 1);
  return out;
}
var pdfDate = (s) => {
  const m = /^D:(\d{4})(\d{2})(\d{2})/.exec(s || "");
  return m ? `${m[1]}-${m[2]}-${m[3]}` : null;
};
function openErrorCode(e) {
  if (e?.name === "PasswordException") {
    return "PASSWORD";
  }
  if (e?.name === "InvalidPDFException" || e?.name === "FormatError" || /Invalid PDF|zero bytes/i.test(e?.message || "")) {
    return "CORRUPT_PDF";
  }
  return "READ_FAILED";
}
async function extract(pdfjs, data, options, limits, progress = () => {
}, renderer = null) {
  const started = Date.now();
  const task = pdfjs.getDocument({
    ...options,
    data,
    verbosity: 0,
    enableXfa: false,
    disableFontFace: true,
    isEvalSupported: false,
    fontExtraProperties: true,
    maxImageSize: 4e7,
    stopAtErrors: false
  });
  let doc;
  try {
    doc = await task.promise;
  } catch (e) {
    await task.destroy().catch(() => {
    });
    throw new ConversionError(openErrorCode(e), e?.name);
  }
  try {
    if (doc.numPages > limits.pages) {
      throw new ConversionError("TOO_MANY_PAGES");
    }
    const { OPS } = pdfjs;
    const meta2 = await doc.getMetadata().catch(() => ({ info: {} }));
    const pages = [];
    let chars = 0, imageCount = 0, skipped = 0;
    for (let n = 1; n <= doc.numPages; n++) {
      if (Date.now() - started > limits.millis) {
        throw new ConversionError("TIMEOUT");
      }
      let page;
      try {
        page = await doc.getPage(n);
      } catch (e) {
        throw new ConversionError("CORRUPT_PDF", e?.name);
      }
      const view = page.getViewport({ scale: 1 });
      const base = view.transform;
      const [ops, annotations, tree] = await Promise.all([page.getOperatorList(), page.getAnnotations().catch(() => []), page.getStructTree().catch(() => null)]);
      const content = await page.getTextContent({ includeMarkedContent: true });
      const { shapes, images } = readGraphics(ops, OPS, base);
      const { items, rotated } = readItems(content, page, base, readTags(tree), readLinks(annotations, base));
      chars += items.reduce((s, i) => s + i.text.length, 0);
      if (chars > limits.chars) {
        throw new ConversionError("TEXT_TOO_LONG");
      }
      const pictures = [];
      for (const box of mergeBoxes(images)) {
        const w = box.x1 - box.x0, h = box.y1 - box.y0;
        const fullPage = w > 0.9 * view.width && h > 0.9 * view.height;
        const picture = { ...box, fullPage, file: null };
        const margin = box.y1 < 0.1 * view.height || box.y0 > 0.9 * view.height;
        if (w < 24 || h < 24 || w * h < 900) {
          continue;
        }
        if (!fullPage && !margin) {
          if (renderer && imageCount < limits.images) {
            picture.file = await renderer(page, box, ++imageCount);
          }
          if (!picture.file) {
            skipped++;
          }
        }
        picture.margin = margin;
        pictures.push(picture);
      }
      pages.push({ page: n, width: view.width, height: view.height, rotation: page.rotate, items, shapes, pictures, rotated });
      page.cleanup();
      progress(n, doc.numPages);
    }
    const info = meta2.info || {};
    return {
      pages,
      outline: await readOutline(doc).catch(() => []),
      skippedImages: skipped,
      tagged: !!(await doc.getMarkInfo().catch(() => null))?.Marked,
      info: {
        title: cleanText(info.Title).trim(),
        author: cleanText(info.Author).trim(),
        language: cleanText(info.Language).trim(),
        created: pdfDate(info.CreationDate),
        modified: pdfDate(info.ModDate),
        producer: cleanText(info.Producer).trim(),
        pages: doc.numPages
      }
    };
  } finally {
    await task.destroy().catch(() => {
    });
  }
}

// src/patterns.js
var ROMAN = "[IVXΙΧ]{1,6}";
var KEYWORDS_1 = "ΚΕΦΑΛΑΙΟ|ΜΕΡΟΣ|ΠΑΡΑΡΤΗΜΑ|ΠΡΟΣΑΡΤΗΜΑ|ΤΙΤΛΟΣ|ΒΙΒΛΙΟ|CHAPTER|PART|ANNEX|APPENDIX|SCHEDULE";
var KEYWORDS_2 = "ΕΝΟΤΗΤΑ|ΤΜΗΜΑ|SECTION";
var KEYWORDS_3 = "ΑΡΘΡΟ|ARTICLE";
var ORDINALS = "ΠΡΩΤΟ|ΔΕΥΤΕΡΟ|ΤΡΙΤΟ|ΤΕΤΑΡΤΟ|ΠΕΜΠΤΟ|ΕΚΤΟ|ΕΒΔΟΜΟ|ΟΓΔΟΟ|ΕΝΑΤΟ|ΔΕΚΑΤΟ|ΠΡΩΤΗ|ΔΕΥΤΕΡΗ|ΤΡΙΤΗ|ONE|TWO|THREE|FOUR|FIVE|SIX";
var plainUpper = (s) => s.normalize("NFD").replace(/\p{Mn}/gu, "").toUpperCase();
var KEYWORD_RE = new RegExp(`^(?:(${KEYWORDS_1})|(${KEYWORDS_2})|(${KEYWORDS_3}))(?:\\s+((?:\\d+(?:\\.\\d+)*|[Α-ΩA-Z]{1,3}\\d{0,2}|${ORDINALS}))['΄΄´’]?)?\\s*(?:[:.\\-–—]\\s*(.*)|(.*))$`, "u");
var DECIMAL_RE = /^(\d{1,2}(?:\.\d{1,2}){0,5})(\.?)\)?\s+(\S.*)$/u;
var ROMAN_RE = new RegExp(`^(${ROMAN})[.:]\\s*(\\S.*)$`, "u");
var LETTER_RE = /^((?:[Α-ΩA-Z]|ΣΤ|ΙΑ|ΙΒ|ΙΓ)\d{0,2})['΄´’]?[.:)]\s*(\S.*)$/u;
function sectionNumber(text) {
  const t = text.trim();
  let m = DECIMAL_RE.exec(t);
  if (m) {
    const depth = m[1].split(".").length;
    if (depth === 1 && !m[2]) {
      return null;
    }
    return /^\p{L}/u.test(m[3].replace(/^[«"“([]/, "")) ? { kind: "decimal", number: m[1], depth, rest: m[3] } : null;
  }
  m = KEYWORD_RE.exec(plainUpper(t));
  if (m) {
    const tier = m[1] ? 1 : m[2] ? 2 : 3;
    const rest = m[5] ?? m[6] ?? "";
    if (m[4] || tier === 1 && !rest.trim()) {
      return { kind: "keyword" + tier, number: m[4] || "", depth: tier, rest };
    }
    return null;
  }
  m = ROMAN_RE.exec(t);
  if (m && !/^[ΙI]$/.test(m[1])) {
    return { kind: "roman", number: m[1], depth: 2, rest: m[2] };
  }
  m = LETTER_RE.exec(t);
  if (m) {
    return { kind: "letter", number: m[1], depth: 1, rest: m[2] };
  }
  return null;
}
var BULLET_RE = /^\s*([•◦▪▫‣●○■□◆◇✓✔➢➤►▶\uf0b7\uf0a7\uf0fc\uf0d8–—\-*·])\s+(?=\S)/u;
var ORDERED_RE = /^\s*(\(?)(\d{1,3}|[a-z]|[ivx]{1,5}|[α-ω]|στ)([.)])\s+(?=\S)/u;
var PAGE_NUM_RE = /^\s*[-–—]?\s*(?:page|σελίδα|σελ\.?)?\s*\d{1,4}(?:\s*(?:of|\/|από)\s*\d{1,4})?\s*[-–—]?\s*$/iu;
var TOC_TITLE_RE = /^\s*(table of contents|contents|πίνακας περιεχομένων|περιεχόμενα)\s*:?\s*$/iu;
var TOC_ENTRY_RE = /(?:\.{3,}|…+|(?:\.\s){3,}|\s{1,})\s*\d{1,4}\s*$/u;
var TOC_LEADER_RE = /(?:\.{4,}|…{2,}|(?:\.\s){4,})\s*\d{1,4}\s*$/u;
var SENTENCE_END = /[.!?;;·:,»”"]\s*$/u;
var PARA_END = /[.!?;;:·»”")]\s*$/u;
var CAPTION_RE = /^\s*(figure|fig\.?|table|chart|diagram|εικόνα|σχήμα|πίνακας|διάγραμμα|γράφημα)\s*[\dΑ-ΩA-Z]{1,3}(?:[.\d]*)\s*[.:)\-–—]/iu;
var NOTE_RE = /^\s*(\d{1,3}|[*†‡§])[\s.)]*(?=\S)/u;
var VERSION_RE = /(?:^|[^\p{L}])(έκδοση|εκδοση|αναθεώρηση|αναθεωρηση|version|revision|rev\.)\s*[:\-–]?\s*v?(\d{1,3}(?:\.\d{1,3}){0,3})(?![\d./]|\s*[/.]\d)/iu;
var VERSION_LINE_RE = /^\s*(?:έκδοση|εκδοση|αναθεώρηση|αναθεωρηση|version|revision|rev\.)\s*[:\-–]?\s*v?\d{1,3}(?:\.\d{1,3}){0,3}\s*$/iu;
var DATE = String.raw`\d{1,2}[/.\-]\d{1,2}[/.\-]\d{2,4}|\d{4}-\d{2}-\d{2}|\d{1,2}(?:η|ης)?\s+\p{L}{3,12}\s+\d{4}`;
var ISSUE_DATE_RE = new RegExp(String.raw`(ημερομηνία(?:\s+(?:έκδοσης|δημοσίευσης|ισχύος))?|ημ\/νία(?:\s+έκδοσης)?|date(?:\s+of\s+(?:issue|publication))?|publication\s+date|issue\s+date|issued)\s*[:\-–]?\s*(${DATE})`, "iu");
var MONTHS = "Ιανουάριος|Φεβρουάριος|Μάρτιος|Απρίλιος|Μάιος|Ιούνιος|Ιούλιος|Αύγουστος|Σεπτέμβριος|Οκτώβριος|Νοέμβριος|Δεκέμβριος|January|February|March|April|May|June|July|August|September|October|November|December";
var DATE_LINE_RE = new RegExp(String.raw`^\s*(${DATE}|(?:${MONTHS})\s+\d{4})\s*$`, "iu");
var OFFICE = "(?:ΥΠΟΥΡΓΕΙΟ|ΥΦΥΠΟΥΡΓΕΙΟ|ΓΕΝΙΚΗ|ΔΙΕΥΘΥΝΣΗ|ΤΜΗΜΑ|MINISTRY|DEPUTY MINISTRY|DIRECTORATE|DEPARTMENT)(?=\\s)";
var STATE_RE = new RegExp(`^(?:ΚΥΠΡΙΑΚΗ ΔΗΜΟΚΡΑΤΙΑ|ΕΛΛΗΝΙΚΗ ΔΗΜΟΚΡΑΤΙΑ|REPUBLIC OF CYPRUS|HELLENIC REPUBLIC)(?:$|\\s+${OFFICE})`, "u");
var OFFICE_RE = new RegExp(`^${OFFICE}`, "u");
var IDENTIFIER_RE = /(?:^|[^\p{L}])(διαδικασία|έντυπο|κωδικός(?:\s+εγγράφου)?|αρ\.\s*εγγράφου|document(?:\s+(?:no|number|id|code))?|form|procedure|reference|ref)\.?\s*[:.]?\s*((?=[^\s:]*\d)\p{Lu}[\p{L}\d]{0,7}(?:[._\-/][\p{L}\d]{1,8}){0,5})(?![\p{L}\d])/iu;
var AUTHORITY_RE = /^\s*(?:εκδούσα αρχή|εκδότης|φορέας έκδοσης|issuing authority|issued by|publisher)\s*[:\-–]\s*(\S.{2,160})$/iu;
var ABBREVIATION_RE = /(?:^|[\s(])(?:αριθ|αρ|άρθ|αρθ|παρ|περ|εδ|ν|π\.δ|κ\.υ\.α|υ\.α|βλ|σελ|πχ|π\.χ|no|nr|art|par|sec|pp?|e\.g|i\.e|cf)\.\s*$/iu;
var endsParagraph = (t) => PARA_END.test(t) && !ABBREVIATION_RE.test(t);

// src/tables.js
var TOL = 2.5;
function segments(shapes, page) {
  const h = [], v = [];
  for (const s of shapes) {
    const w = s.x1 - s.x0, t = s.y1 - s.y0;
    if (w > 0.97 * page.width && t > 0.97 * page.height) {
      continue;
    }
    if (s.color && /^#f[a-f0-9]f[a-f0-9]f[a-f0-9]$/i.test(s.color) && !s.stroked) {
      continue;
    }
    if (t <= 2 && w >= 4) {
      h.push({ y: (s.y0 + s.y1) / 2, x0: s.x0, x1: s.x1 });
    } else if (w <= 2 && t >= 4) {
      v.push({ x: (s.x0 + s.x1) / 2, y0: s.y0, y1: s.y1 });
    } else if (s.stroked && w >= 8 && t >= 8) {
      h.push({ y: s.y0, x0: s.x0, x1: s.x1 }, { y: s.y1, x0: s.x0, x1: s.x1 });
      v.push({ x: s.x0, y0: s.y0, y1: s.y1 }, { x: s.x1, y0: s.y0, y1: s.y1 });
    }
  }
  return { h: join(h, "y", "x0", "x1"), v: join(v, "x", "y0", "y1") };
}
function join(list, at, from, to) {
  const out = [];
  for (const s of [...list].sort((a, b) => a[at] - b[at] || a[from] - b[from])) {
    const p = out.find((o) => Math.abs(o[at] - s[at]) <= 1.5 && s[from] <= o[to] + 5 && s[to] >= o[from] - 5);
    if (p) {
      p[from] = Math.min(p[from], s[from]);
      p[to] = Math.max(p[to], s[to]);
    } else {
      out.push({ ...s });
    }
  }
  return out;
}
var cluster = (vals) => {
  const out = [];
  for (const v of [...vals].sort((a, b) => a - b)) {
    if (!out.length || v - out[out.length - 1] > TOL) {
      out.push(v);
    }
  }
  return out;
};
var centre = (i) => [(i.x0 + i.x1) / 2, (i.y0 + i.y1) / 2];
var cellOf = (items, extra = {}) => ({ items, colspan: 1, rowspan: 1, ...extra });
function tagged(items) {
  const byId = /* @__PURE__ */ new Map();
  for (const it of items) {
    if (it.tag?.cell) {
      const c = it.tag.cell;
      byId.set(c.table, [...byId.get(c.table) || [], it]);
    }
  }
  const out = [];
  for (const list of byId.values()) {
    const rowIds = [...new Set(list.map((i) => i.tag.cell.row))].sort((a, b) => a - b);
    const cols = Math.max(...list.map((i) => i.tag.cell.col)) + 1;
    if (cols < 2 || !list.some((i) => i.text.trim())) {
      continue;
    }
    const rows = rowIds.map((r) => Array.from({ length: cols }, (_, c) => {
      const own = list.filter((i) => i.tag.cell.row === r && i.tag.cell.col === c);
      return cellOf(own, { th: own.some((i) => i.tag.cell.th) });
    }));
    out.push({ rows, used: list, method: "tagged" });
  }
  return out;
}
function ruled(items, seg) {
  const groups = [];
  const touch = (a, b) => a.x0 <= b.x1 + TOL && b.x0 <= a.x1 + TOL && a.y0 <= b.y1 + TOL && b.y0 <= a.y1 + TOL;
  const all = [...seg.h.map((s) => ({ x0: s.x0, x1: s.x1, y0: s.y, y1: s.y, h: s })), ...seg.v.map((s) => ({ x0: s.x, x1: s.x, y0: s.y0, y1: s.y1, v: s }))];
  for (const s of all) {
    const hit = groups.filter((g) => g.some((o) => !!o.h !== !!s.h && touch(o, s)));
    const merged = [s, ...hit.flat()];
    hit.forEach((g) => groups.splice(groups.indexOf(g), 1));
    groups.push(merged);
  }
  const out = [];
  for (const g of groups) {
    const hs = g.filter((s) => s.h).map((s) => s.h), vs = g.filter((s) => s.v).map((s) => s.v);
    const xs = cluster(vs.map((s) => s.x)), ys = cluster(hs.map((s) => s.y));
    const R = ys.length - 1, C = xs.length - 1;
    if (C < 2 || R < 1 || R * C > 2e4) {
      continue;
    }
    const wall = (x, y0, y1) => vs.some((s) => Math.abs(s.x - x) <= TOL && s.y0 <= y0 + 3 && s.y1 >= y1 - 3);
    const floor = (y, x0, x1) => hs.some((s) => Math.abs(s.y - y) <= TOL && s.x0 <= x0 + 3 && s.x1 >= x1 - 3);
    const owner = Array.from({ length: R }, (_, r) => Array.from({ length: C }, (__, c) => r * C + c));
    const relabel = (a, b) => owner.forEach((row) => row.forEach((o, c) => {
      if (o === b) {
        row[c] = a;
      }
    }));
    for (let r = 0; r < R; r++) {
      for (let c = 0; c < C; c++) {
        if (c + 1 < C && !wall(xs[c + 1], ys[r], ys[r + 1]) && owner[r][c] !== owner[r][c + 1]) {
          relabel(owner[r][c], owner[r][c + 1]);
        }
        if (r + 1 < R && !floor(ys[r + 1], xs[c], xs[c + 1]) && owner[r][c] !== owner[r + 1][c]) {
          relabel(owner[r][c], owner[r + 1][c]);
        }
      }
    }
    const used = items.filter((i) => {
      const [x, y] = centre(i);
      return x >= xs[0] - 1 && x <= xs[C] + 1 && y >= ys[0] - 1 && y <= ys[R] + 1;
    });
    if (!used.some((i) => i.text.trim())) {
      continue;
    }
    const at = (i) => {
      const [x, y] = centre(i);
      const c = Math.max(0, xs.findIndex((v, k) => k < C && x < xs[k + 1])), r = Math.max(0, ys.findIndex((v, k) => k < R && y < ys[k + 1]));
      return owner[r][x >= xs[C] ? C - 1 : c];
    };
    const rows = [];
    let irregular = false;
    const done = /* @__PURE__ */ new Set();
    for (let r = 0; r < R; r++) {
      const row = [];
      for (let c = 0; c < C; c++) {
        const o = owner[r][c];
        if (done.has(o)) {
          continue;
        }
        done.add(o);
        let cs = 1, rs = 1;
        while (c + cs < C && owner[r][c + cs] === o) {
          cs++;
        }
        while (r + rs < R && owner[r + rs][c] === o) {
          rs++;
        }
        const area = owner.flat().filter((v) => v === o).length;
        if (area !== cs * rs) {
          irregular = true;
        }
        row.push(cellOf(used.filter((i) => at(i) === o), { colspan: cs, rowspan: rs }));
      }
      rows.push(row);
    }
    const cells = rows.flat();
    if (irregular || cells.length < 2 || rows.filter((r) => r.length).length < 1) {
      out.push({ failed: true, used });
      continue;
    }
    out.push({ rows: rows.filter((r) => r.length), used, method: "grid", merged: cells.some((c) => c.colspan * c.rowspan > 1) });
  }
  return out;
}
function ruleSeparated(items, seg, page) {
  const out = [];
  const pool = seg.h.filter((s) => s.x1 - s.x0 > 0.3 * page.width).sort((a, b) => a.y - b.y);
  while (pool.length) {
    const first = pool.shift();
    const stack = [first];
    for (let k = 0; k < pool.length; ) {
      const s = pool[k];
      if (Math.abs(s.x0 - first.x0) < 8 && Math.abs(s.x1 - first.x1) < 8 && s.y - stack[stack.length - 1].y < 0.25 * page.height) {
        stack.push(s);
        pool.splice(k, 1);
      } else {
        k++;
      }
    }
    const visible = items.filter((i) => i.text.trim() && i.x0 >= first.x0 - 6 && i.x1 <= first.x1 + 6);
    const height = median(visible.map((i) => i.y1 - i.y0)) || 12;
    const ys = cluster(stack.map((s) => s.y));
    const bands = [];
    for (let k = 0; k + 1 < ys.length; k++) {
      bands.push([ys[k], ys[k + 1]]);
    }
    if (bands.length < 2) {
      continue;
    }
    const inBand = (b) => visible.filter((i) => {
      const y = centre(i)[1];
      return y > b[0] && y < b[1];
    });
    const starts = (list) => {
      const s = [...list].sort((a, b) => a.x0 - b.x0);
      const res = [];
      let right = -Infinity;
      for (const i of s) {
        if (i.x0 - right > 1.1 * height) {
          res.push(i.x0);
        }
        right = Math.max(right, i.x1);
      }
      return res;
    };
    const above = [ys[0] - 2.6 * height, ys[0]];
    const rowStarts = bands.map((b) => starts(inBand(b)));
    const cols = median(rowStarts.map((s) => s.length));
    const model = rowStarts.find((s) => s.length === cols);
    const fits = (s) => s.length === cols && s.every((x, k) => Math.abs(x - model[k]) <= 6);
    if (cols < 2 || cols > 12 || !rowStarts.every(fits)) {
      continue;
    }
    if (fits(starts(inBand(above)))) {
      bands.unshift(above);
    }
    const columnOf = (i) => {
      let c = 0;
      model.forEach((x, k) => {
        if (i.x0 >= x - 6) {
          c = k;
        }
      });
      return c;
    };
    const used = [];
    const rows = bands.map((b) => {
      const own = items.filter((i) => {
        const y = centre(i)[1];
        return y > b[0] && y < b[1] && i.x0 >= first.x0 - 6 && i.x1 <= first.x1 + 6;
      });
      used.push(...own);
      return model.map((_, c) => cellOf(own.filter((i) => columnOf(i) === c)));
    });
    out.push({ rows, used, method: "rules" });
  }
  return out;
}
var boundsOf = (list) => ({ x0: Math.min(...list.map((i) => i.x0)), y0: Math.min(...list.map((i) => i.y0)), x1: Math.max(...list.map((i) => i.x1)), y1: Math.max(...list.map((i) => i.y1)) });
function findTables(page) {
  const seg = segments(page.shapes, page);
  const tables = [];
  let failed = 0;
  let rest = page.items;
  for (const finder of [(i) => tagged(i), (i) => ruled(i, seg), (i) => ruleSeparated(i, seg, page)]) {
    for (const t of finder(rest)) {
      if (t.failed) {
        failed++;
        continue;
      }
      const used = new Set(t.used);
      if (t.used.some((i) => !rest.includes(i))) {
        continue;
      }
      rest = rest.filter((i) => !used.has(i));
      tables.push({ kind: "table", page: page.page, rows: t.rows, method: t.method, ...boundsOf(t.used), colX: columnsOf(t.rows) });
    }
  }
  return { tables, rest, failed, seg };
}
var columnsOf = (rows) => {
  const r = rows.find((x) => x.every((c) => c.items.length));
  return r ? r.map((c) => Math.min(...c.items.map((i) => i.x0))) : [];
};

// src/layout.js
var half = (n) => Math.round(n * 2) / 2;
function clusterLines(items) {
  const rows = [];
  for (const it of [...items].sort((a, b) => a.base - b.base || a.x0 - b.x0)) {
    const h = it.y1 - it.y0;
    const row = rows.slice(-5).reverse().find((r) => Math.min(r.y1, it.y1) - Math.max(r.y0, it.y0) >= 0.5 * Math.min(h, r.y1 - r.y0));
    if (row) {
      row.items.push(it);
      if (it.size >= 0.85 * row.size) {
        row.y0 = Math.min(row.y0, it.y0);
        row.y1 = Math.max(row.y1, it.y1);
        row.size = Math.max(row.size, it.size);
      }
    } else {
      rows.push({ items: [it], y0: it.y0, y1: it.y1, size: it.size });
    }
  }
  return rows;
}
function makeLine(items, page) {
  const sorted = [...items].sort((a, b) => a.x0 - b.x0);
  const vis = sorted.filter((i) => i.text.trim());
  if (!vis.length) {
    return null;
  }
  const len = (f) => vis.reduce((s, i) => s + (f(i) ? i.text.trim().length : 0), 0);
  const total = len(() => true);
  const size = Number(mode(vis.map((i) => ({ key: half(i.size), n: i.text.trim().length })), (v) => v.n));
  const base = median(vis.filter((i) => half(i.size) === size).map((i) => i.base));
  const runs = [];
  let prev = null;
  for (const it of sorted) {
    if (!it.text.trim() && (!prev || it.x0 < vis[0].x0)) {
      continue;
    }
    const small = it.size <= 0.85 * size;
    const sup = small && it.base < base - 0.12 * size && it.text.trim() !== "";
    if (prev && !/\s$/.test(prev.text) && !/^\s/.test(it.text) && it.x0 - prev.x1 > 0.22 * size) {
      runs.push(run(" "));
    }
    runs.push(run(it.text, { bold: it.bold, italic: it.italic, sup, href: it.href }));
    prev = it;
  }
  const x0 = vis[0].x0, x1 = Math.max(...vis.map((i) => i.x1));
  const main = vis.filter((i) => half(i.size) === size);
  return {
    kind: "line",
    page: page.page,
    runs: tidyRuns(runs),
    size,
    base,
    x0,
    x1,
    y0: Math.min(...main.map((i) => i.y0)),
    y1: Math.max(...main.map((i) => i.y1)),
    bold: len((i) => i.bold) / total,
    italic: len((i) => i.italic) / total,
    tagHeading: len((i) => i.tag?.heading) / total >= 0.6,
    note: len((i) => i.tag?.note) / total >= 0.6,
    // Browsers and some office programs draw the bullet as a shape. Then only the tags say that a list item starts here.
    item: vis[0].tag?.item?.label && !vis[0].tag.item.printed && !vis[0].tag.cell ? vis[0].tag.item : null,
    artifact: vis.every((i) => i.artifact),
    shaded: shadedBehind(vis, page),
    gap: vis.reduce((g, i, k) => k ? Math.max(g, i.x0 - vis[k - 1].x1) : 0, 0)
  };
}
function shadedBehind(vis, page) {
  const x0 = vis[0].x0, x1 = Math.max(...vis.map((i) => i.x1));
  const y0 = Math.min(...vis.map((i) => i.y0)), y1 = Math.max(...vis.map((i) => i.y1));
  const cy = (y0 + y1) / 2, h = y1 - y0;
  return page.shapes.some((s) => s.filled && s.color && !/^#f[a-f0-9]f[a-f0-9]f[a-f0-9]$/i.test(s.color) && s.y0 < cy - 0.2 * h && s.y1 > cy + 0.2 * h && s.y1 - s.y0 < 3 * h && s.x0 <= x0 + 3 && s.x1 >= x1 - 3 && s.x1 - s.x0 > 0.4 * page.width);
}
function readingOrder(items, page, size) {
  const rows = clusterLines(items.filter((i) => i.text.trim()));
  const blank = items.filter((i) => !i.text.trim());
  const gapsOf = (r) => {
    const s = [...r.items].sort((a, b) => a.x0 - b.x0);
    const g = [[0, s[0].x0]];
    let right = s[0].x1;
    for (const i of s.slice(1)) {
      if (i.x0 - right > 1.1 * size) {
        g.push([right, i.x0]);
      }
      right = Math.max(right, i.x1);
    }
    g.push([right, page.width]);
    return g;
  };
  const out = [];
  let columns = false;
  let k = 0;
  const plain = (r) => out.push([...r.items]);
  while (k < rows.length) {
    let best = null;
    for (const seed of gapsOf(rows[k]).slice(1, -1)) {
      let band = [...seed], n = k;
      while (n < rows.length) {
        const hit = gapsOf(rows[n]).map((g) => [Math.max(g[0], band[0]), Math.min(g[1], band[1])]).find((g) => g[1] - g[0] >= 1.1 * size);
        if (!hit) {
          break;
        }
        band = hit;
        n++;
      }
      const mid = (band[0] + band[1]) / 2;
      const left = rows.slice(k, n).map((r) => r.items.filter((i) => i.x1 <= mid)).filter((r) => r.length);
      const right = rows.slice(k, n).map((r) => r.items.filter((i) => i.x0 >= mid)).filter((r) => r.length);
      const avg = (side) => side.reduce((s, r) => s + r.reduce((a, i) => a + i.text.length, 0), 0) / (side.length || 1);
      if (left.length >= 5 && right.length >= 5 && avg(left) >= 18 && avg(right) >= 18) {
        best = { n, left, right };
        break;
      }
    }
    if (best) {
      columns = true;
      out.push(...best.left, ...best.right);
      k = best.n;
    } else {
      plain(rows[k++]);
    }
  }
  for (const b of blank) {
    const line = out.find((l) => Math.abs(l[0].base - b.base) < 0.5 * size && b.x0 >= Math.min(...l.map((i) => i.x0)) && b.x1 <= Math.max(...l.map((i) => i.x1)) + 1);
    if (line) {
      line.push(b);
    }
  }
  return { lines: out.map((l) => makeLine(l, page)).filter(Boolean), columns };
}
var cellRuns = (cell, page) => {
  const runs = [];
  for (const row of clusterLines(cell.items)) {
    const l = makeLine(row.items, page);
    if (l) {
      if (runs.length) {
        runs.push(run(" "));
      }
      runs.push(...l.runs);
    }
  }
  return tidyRuns(runs);
};
function noteRule(seg, page) {
  const c = seg.h.filter((s) => s.y > 0.4 * page.height && s.x1 - s.x0 > 0.08 * page.width && s.x1 - s.x0 < 0.45 * page.width && s.x0 < 0.3 * page.width);
  return c.length ? Math.max(...c.map((s) => s.y)) : null;
}
function readLayout(pages, flags) {
  const found = pages.map(findTables);
  const sizes = (itemsOf) => pages.flatMap((p, k) => itemsOf(p, k).filter((i) => i.text.trim() && i.y0 > 0.08 * p.height && i.y1 < 0.92 * p.height).map((i) => ({ key: half(i.size), n: i.text.length })));
  const outside = sizes((p, k) => found[k].rest);
  const enough = outside.reduce((n, v) => n + v.n, 0) >= 1500;
  const body = Number(mode(enough ? outside : sizes((p) => p.items), (v) => v.n)) || 10;
  const flow = [];
  for (const [k, p] of pages.entries()) {
    const { tables, rest, failed, seg } = found[k];
    if (failed) {
      flags.push({ code: "table_not_reconstructed", severity: "warning", page: p.page, message: "The borders of a table on this page do not form a regular grid. Its text was kept as paragraphs. Compare it with the original PDF." });
    }
    const rotated = rest.filter((i) => !i.upright && i.text.trim());
    const { lines, columns } = readingOrder(rest.filter((i) => i.upright), p, body);
    if (rotated.length) {
      flags.push({ code: "rotated_text", severity: "warning", page: p.page, message: "Some text on this page is rotated. It was kept, but its position may be wrong." });
      lines.push(...rotated.map((i) => makeLine([i], p)).filter(Boolean));
    }
    if (columns) {
      flags.push({ code: "columns_detected", severity: "info", page: p.page, message: "This page has more than one column. The left column was read before the right one. Check the reading order." });
    }
    const rule = noteRule(seg, p);
    lines.forEach((l) => {
      l.underRule = rule !== null && l.y0 > rule - 1;
      l.zone = l.y1 < 0.085 * p.height ? "top" : l.y0 > 0.915 * p.height ? "bottom" : null;
      l.pageHeight = p.height;
    });
    for (const t of tables) {
      t.rows = t.rows.map((r) => r.map((c) => {
        const vis = c.items.filter((i) => i.text.trim());
        return { runs: cellRuns(c, p), colspan: c.colspan, rowspan: c.rowspan, th: !!c.th, bold: vis.length > 0 && vis.every((i) => i.bold) };
      }));
    }
    const blocks = [...lines];
    for (const b of [...tables, ...p.pictures.filter((i) => i.file).map((i) => ({ kind: "image", page: p.page, ...i }))].sort((a, c) => a.y0 - c.y0)) {
      const at = blocks.findIndex((l) => l.y0 >= b.y0 - 1 && l.x0 < b.x1 && l.x1 > b.x0);
      blocks.splice(at < 0 ? blocks.length : at, 0, b);
    }
    flow.push(...blocks);
  }
  return { flow, body };
}
var GREEK_ORDER = ["α", "β", "γ", "δ", "ε", "στ", "ζ", "η", "θ", "ι", "ια", "ιβ"];
var ROMANS = ["i", "ii", "iii", "iv", "v", "vi", "vii", "viii", "ix", "x", "xi", "xii"];
function markerOf(text) {
  let m = BULLET_RE.exec(text);
  if (m) {
    return { type: "bullet", raw: m[1], length: m[0].length, options: [] };
  }
  m = ORDERED_RE.exec(text);
  if (!m) {
    return null;
  }
  const v = m[2];
  const options = [];
  if (/^\d+$/.test(v)) {
    options.push(["1", Number(v)]);
  }
  if (ROMANS.includes(v)) {
    options.push(["i", ROMANS.indexOf(v) + 1]);
  }
  if (/^[a-z]$/.test(v)) {
    options.push(["a", v.charCodeAt(0) - 96]);
  }
  if (GREEK_ORDER.includes(v)) {
    options.push(["α", GREEK_ORDER.indexOf(v) + 1]);
  }
  return { type: "ordered", raw: m[0].trim(), length: m[0].length, options };
}
function groupLines(flow, body, headings) {
  const units = [];
  let cur = null;
  let prev = null;
  const close = () => {
    if (cur) {
      units.push(finish(cur));
      cur = null;
    }
  };
  const right = Math.max(0, ...flow.filter((l) => l.kind === "line" && !l.zone).map((l) => l.x1));
  for (const l of flow) {
    if (l.kind !== "line") {
      close();
      prev = null;
      units.push(l);
      continue;
    }
    const text = runsText(l.runs);
    const drawn = l.item && (!prev || prev.item !== l.item);
    const marker = markerOf(text) || (drawn ? { type: "bullet", raw: "", length: 0, options: [] } : null);
    const gap = prev && prev.page === l.page ? l.y0 - prev.y1 : Infinity;
    const head = headings.get(l);
    const isNote = !head && (l.note || l.underRule && l.size < 0.97 * body);
    const lastText = cur ? runsText(cur.lines[cur.lines.length - 1].runs) : "";
    const sameSize = cur && Math.abs(l.size - cur.size) <= 0.6;
    const near = gap <= 1.05 * l.size && gap > -1.2 * l.size;
    const last = cur ? cur.lines[cur.lines.length - 1] : null;
    const unfinished = cur && last.x1 > right - 5 * l.size && !endsParagraph(lastText);
    let join2 = false;
    if (cur && !l.artifact && !l.zone && !cur.lines[0].zone && near) {
      if (head) {
        join2 = cur.role === "heading" && head.continues;
      } else if (isNote) {
        join2 = cur.role === "footnote" && !NOTE_RE.test(text);
      } else if (marker && !(unfinished && /^([–—\-*·]|[^\d(].{0,2}\.)$/u.test(marker.raw) && cur.role === "paragraph")) {
        join2 = false;
      } else if (l.item && cur.lines[0].item === l.item) {
        join2 = sameSize;
      } else if (cur.role === "paragraph") {
        const shortEnd = last.x1 < right - 6 * l.size && endsParagraph(lastText);
        const indented = l.x0 > cur.left + 1.2 * l.size && endsParagraph(lastText);
        const wider = cur.spacing !== null && gap > cur.spacing + 0.25 * l.size && endsParagraph(lastText);
        join2 = sameSize && !shortEnd && !indented && !wider && !sectionNumber(text)?.kind.startsWith("keyword");
      } else if (cur.role === "list_item") {
        join2 = sameSize && (l.x0 >= cur.markerX + 0.3 * l.size || unfinished);
      }
    }
    if (join2) {
      cur.lines.push(l);
      cur.spacing = gap;
      cur.left = Math.min(cur.left, l.x0);
      prev = l;
      continue;
    }
    close();
    cur = { role: head ? "heading" : isNote ? "footnote" : marker && !l.zone && !l.artifact ? "list_item" : "paragraph", lines: [l], size: l.size, left: l.x0, markerX: l.x0, marker, head, spacing: null };
    prev = l;
  }
  close();
  return units;
  function finish(c) {
    const runs = [];
    let hyphen = false;
    c.lines.forEach((l, i) => {
      if (i) {
        const before = runs[runs.length - 1].text, after = l.runs[0].text;
        if (/\p{L}-$/u.test(before) && /^\p{Ll}/u.test(after)) {
          hyphen = true;
        } else {
          runs.push(run(" "));
        }
      }
      runs.push(...l.runs.map((r) => ({ ...r })));
    });
    const a = c.lines[0], z = c.lines[c.lines.length - 1];
    const u = {
      kind: "text",
      role: c.role,
      page: a.page,
      endPage: z.page,
      runs: tidyRuns(runs),
      size: c.size,
      x0: c.left,
      y0: a.y0,
      x1: Math.max(...c.lines.map((l) => l.x1)),
      y1: z.y1,
      bold: a.bold,
      italic: a.italic,
      zone: a.zone,
      artifact: a.artifact,
      head: c.head,
      hyphen,
      pageHeight: a.pageHeight,
      lastX1: z.x1,
      fullWidth: z.x1 > right - 4 * c.size
    };
    if (c.role === "list_item") {
      u.marker = c.marker;
      u.markerX = c.markerX;
      u.full = u.runs;
      u.runs = dropChars(u.runs, c.marker.length);
    }
    if (c.role === "footnote") {
      const m = NOTE_RE.exec(runsText(u.runs));
      u.noteId = m ? m[1] : null;
      u.full = u.runs;
      if (m) {
        u.runs = dropChars(u.runs, m[0].length);
      }
    }
    return u;
  }
}
var isPageNumber = (t) => PAGE_NUM_RE.test(cleanWs(t));

// src/headings.js
var ACCEPT = 4;
var STRONG = 6;
function scoreLine(line, ctx) {
  const text = cleanWs(runsText(line.runs));
  const number = sectionNumber(text);
  const reasons = [];
  let score = 0;
  const add = (n, why) => {
    score += n;
    reasons.push(why);
  };
  if (line.zone || line.artifact || line.underRule && line.size < 0.97 * ctx.body || text.length < 2 || text.length > 220 || CAPTION_RE.test(text) || VERSION_LINE_RE.test(text) || DATE_LINE_RE.test(text) || TOC_LEADER_RE.test(text) || ISSUE_DATE_RE.test(text) || !/\p{L}{2}/u.test(text)) {
    return { score: 0, reasons: ["excluded"], number };
  }
  const bold = line.bold >= 0.8;
  const ratio = line.size / ctx.body;
  if (line.tagHeading) {
    add(3, "tagged as a heading in the PDF");
  }
  if (ctx.outline.has(fold(text).replace(/\s+/g, " "))) {
    add(3, "matches a bookmark");
  }
  if (line.shaded) {
    add(2, "coloured bar behind the line");
  }
  if (bold) {
    add(2, "bold");
  }
  if (ratio >= 1.3) {
    add(3, "much larger than body text");
  } else if (ratio >= 1.12) {
    add(2, "larger than body text");
  }
  if (number) {
    add({ decimal: 2, keyword1: 3, keyword2: 3, keyword3: 3, roman: 1, letter: 1 }[number.kind], `section number "${number.number}"`);
  }
  if (ctx.gap > 0.6 * line.size) {
    add(1, "space above");
  }
  if (line.x1 < ctx.right - 6 * line.size) {
    add(1, "short line");
  }
  if (text.length <= 120 && plainUpper(text) === text.normalize("NFD").replace(/\p{Mn}/gu, "") && /\p{Lu}{3}/u.test(text)) {
    add(1, "capitals");
  }
  if (SENTENCE_END.test(text) && !/[»")]\s*$/.test(text)) {
    add(-3, "ends like a sentence");
  }
  if (ctx.prev && ctx.gap < 0.6 * line.size && ctx.prevText && !SENTENCE_END.test(ctx.prevText) && ctx.prev.x1 > ctx.right - 4 * line.size && !line.shaded && !line.tagHeading) {
    add(-3, "continues the sentence above");
  }
  if (/^\p{Ll}/u.test(text)) {
    add(-2, "starts in lower case");
  }
  const visual = line.tagHeading || line.shaded || bold || ratio >= 1.12 || reasons.includes("matches a bookmark") || number && number.kind.startsWith("keyword") && score >= ACCEPT;
  return { score: visual ? score : Math.min(score, ACCEPT - 1), reasons, number };
}
function findHeadings(flow, body, outline) {
  const lines = flow.filter((l) => l.kind === "line");
  const main = lines.filter((l) => !l.zone && !l.artifact);
  const right = Math.max(0, ...main.map((l) => l.x1));
  const marks = new Set(outline.map((o) => fold(cleanWs(o.title))));
  const found = /* @__PURE__ */ new Map();
  let prev = null;
  for (const l of flow) {
    if (l.kind !== "line") {
      prev = null;
      continue;
    }
    const gap = prev && prev.page === l.page ? l.y0 - prev.y1 : Infinity;
    const r = scoreLine(l, { body, right, gap, prev, prevText: prev && prev.page === l.page ? runsText(prev.runs) : "", outline: marks });
    const before = prev && found.get(prev);
    if (before && !r.number && r.reasons[0] !== "excluded" && gap < 0.9 * l.size && Math.abs(l.size - prev.size) <= 0.6 && Math.abs(l.bold - prev.bold) < 0.3 && l.shaded === prev.shaded && (prev.x1 > right - 8 * l.size || l.tagHeading && prev.tagHeading || l.size >= 1.3 * body) && (l.bold >= 0.8 || l.shaded || l.tagHeading || l.size >= 1.12 * body)) {
      found.set(l, { ...before, continues: true });
    } else if (r.score >= ACCEPT) {
      found.set(l, { ...r, continues: false });
    }
    prev = l;
  }
  return found;
}
var signature = (u) => `${Math.round(u.size * 2)}|${u.bold >= 0.8}|${u.italic >= 0.8}`;
function numberBareIntegers(heads) {
  const found = heads.map((u) => [u, u.head.number ? null : /^(\d{1,2})\s+(\p{Lu}.*)$/u.exec(cleanWs(runsText(u.runs)))]).filter(([, m]) => m);
  if (found.length > 1 && found.every(([, m], i) => Number(m[1]) === i + 1)) {
    found.forEach(([u, m]) => {
      u.head = { ...u.head, number: { kind: "decimal", number: m[1], depth: 1, rest: m[2] } };
    });
  }
}
function assignLevels(heads, flags) {
  const styleLevel = /* @__PURE__ */ new Map();
  let decimal = 0, order = [];
  const rank = (kind) => {
    const at = order.indexOf(kind);
    if (at >= 0) {
      order = order.slice(0, at + 1);
      return at + 1;
    }
    order.push(kind);
    return order.length;
  };
  numberBareIntegers(heads);
  for (const u of heads) {
    const n = u.head.number;
    if (n?.kind === "decimal") {
      const outer = order.filter((k) => k !== "decimal" && order.indexOf(k) < (order.includes("decimal") ? order.indexOf("decimal") : order.length) && k.startsWith("keyword")).length;
      if (!order.includes("decimal")) {
        order.push("decimal");
      } else {
        order = order.slice(0, order.indexOf("decimal") + 1);
      }
      u.level = outer + n.depth;
      decimal = u.level;
    } else if (n) {
      const at = rank(n.kind);
      u.level = order[0] === "decimal" ? Math.max(2, at) : at;
      if (n.kind === "keyword1") {
        u.level = 1;
        order = ["keyword1"];
      }
    } else {
      u.level = 0;
    }
    u.level = Math.min(u.level, 5);
    if (n && !styleLevel.has(signature(u))) {
      styleLevel.set(signature(u), u.level);
    }
  }
  const sizes = [...new Set(heads.filter((u) => !u.level).map((u) => Math.round(u.size * 2) / 2))].sort((a, b) => b - a);
  const numbered = heads.some((u) => u.head.number);
  let last = 0;
  for (const u of heads) {
    u.number = u.head.number?.number || null;
    if (!u.level) {
      u.level = styleLevel.get(signature(u)) || (numbered ? Math.min(last + 1, 5) : Math.min(sizes.indexOf(Math.round(u.size * 2) / 2) + 1, 5));
      styleLevel.set(signature(u), u.level);
      flags.push({ code: "heading_level_inferred", severity: "warning", page: u.page, detail: cleanWs(runsText(u.runs)).slice(0, 80), message: `The level of the heading "${cleanWs(runsText(u.runs)).slice(0, 80)}" was inferred from its appearance. Check the hierarchy.` });
    }
    if (u.level > last + 1 && last) {
      flags.push({ code: "heading_level_skipped", severity: "warning", page: u.page, detail: cleanWs(runsText(u.runs)).slice(0, 80), message: `The heading "${cleanWs(runsText(u.runs)).slice(0, 80)}" skips a level.` });
    }
    u.confidence = Math.min(0.98, 0.5 + 0.08 * u.head.score);
    if (u.head.score < STRONG) {
      flags.push({ code: "heading_uncertain", severity: "warning", page: u.page, detail: cleanWs(runsText(u.runs)).slice(0, 80), message: `"${cleanWs(runsText(u.runs)).slice(0, 80)}" was treated as a heading (${u.head.reasons.join(", ")}). Confirm it.` });
    }
    last = u.level;
  }
  const counters = /* @__PURE__ */ new Map();
  for (const u of heads) {
    if (u.head.number?.kind !== "decimal") {
      continue;
    }
    const parts = u.number.split(".").map(Number), key = parts.slice(0, -1).join(".");
    const before = counters.get(key);
    if (before !== void 0 && parts.at(-1) > before + 1) {
      flags.push({ code: "numbering_gap", severity: "info", page: u.page, detail: `${[...parts.slice(0, -1), before].join(".")} → ${u.number}`, message: `The numbering jumps from ${[...parts.slice(0, -1), before].join(".")} to ${u.number}. It was kept as in the original.` });
    }
    counters.set(key, parts.at(-1));
    [...counters.keys()].filter((k) => k.startsWith(u.number + ".") || k === u.number).forEach((k) => counters.delete(k));
  }
  return decimal;
}

// src/normalize.js
var textOf = (u) => cleanWs(runsText(u.full || u.runs));
function stripFurniture(flow, pages, body, removed) {
  const groups = /* @__PURE__ */ new Map();
  for (const l of flow) {
    if (l.kind !== "line") {
      continue;
    }
    const margin = l.zone || l.artifact && (l.y1 < 0.15 * l.pageHeight ? "top" : l.y0 > 0.85 * l.pageHeight ? "bottom" : null);
    if (margin) {
      const key = margin + "|" + furnitureKey(runsText(l.runs));
      groups.set(key, [...groups.get(key) || [], l]);
    }
  }
  const drop = /* @__PURE__ */ new Set();
  const furniture = [];
  for (const [key, list] of groups) {
    const where = key.split("|")[0];
    const pagesHit = new Set(list.map((l) => l.page));
    const text = cleanWs(runsText(list[0].runs));
    const pageNumber = list.every((l) => isPageNumber(runsText(l.runs)));
    const repeated = pages.length > 1 && pagesHit.size >= Math.max(2, Math.ceil(0.4 * pages.length));
    const marked = list.every((l) => l.artifact);
    const big = list[0].size >= 1.2 * body && !marked;
    if (!pageNumber && !marked && (!repeated || big || text.split(" ").length > 25)) {
      list.forEach((l) => {
        l.zone = null;
      });
      continue;
    }
    list.forEach((l) => drop.add(l));
    const kind = pageNumber ? "page_number" : where === "top" ? "running_header" : "running_footer";
    furniture.push({ kind, text });
    removed.push({ kind, text, pages: [...pagesHit], reason: marked ? "Marked as a running header or footer in the PDF." : "Repeated in the page margin." });
  }
  return { flow: flow.filter((l) => !drop.has(l)), furniture };
}
function stripToc(units, removed, flags) {
  const start = units.findIndex((u, i) => u.kind === "text" && (TOC_TITLE_RE.test(textOf(u)) && units[i + 1]?.kind === "text" && TOC_ENTRY_RE.test(textOf(units[i + 1])) || TOC_LEADER_RE.test(textOf(u)) && units.slice(i, i + 3).every((n) => n.kind === "text" && TOC_ENTRY_RE.test(textOf(n))) && units.length > i + 2));
  if (start < 0) {
    return units;
  }
  let end = start + 1;
  const text = (i, re) => units[i]?.kind === "text" && re.test(textOf(units[i]));
  for (let more = true; more; ) {
    const wrapped = [1, 2].find((n) => text(end + n, TOC_LEADER_RE) && units[end + n].page === units[end].page && units.slice(end, end + n).every((u) => u.kind === "text"));
    more = text(end, TOC_ENTRY_RE) || !!wrapped;
    end += text(end, TOC_ENTRY_RE) ? 1 : wrapped ? wrapped + 1 : 0;
  }
  const taken = units.slice(start, end);
  removed.push({ kind: "source_toc", text: taken.map(textOf).join("\n"), pages: [...new Set(taken.map((u) => u.page))], reason: "Replaced by the generated table of contents." });
  flags.push({ code: "source_toc_replaced", severity: "info", page: taken[0].page, message: "The table of contents printed in the PDF was not copied. The page builds its own." });
  return [...units.slice(0, start), ...units.slice(end)];
}
function joinAcrossPages(units) {
  const out = [];
  for (const u of units) {
    const p = [...out].reverse().find((x) => !(x.kind === "text" && x.role === "footnote"));
    if (p && p.kind === "text" && u.kind === "text" && u.role === "paragraph" && ["paragraph", "list_item"].includes(p.role) && u.page === p.endPage + 1 && !p.crossed && Math.abs(p.size - u.size) <= 0.6 && !endsParagraph(runsText(p.runs)) && p.fullWidth && (/^[\p{Ll}\d(«]/u.test(runsText(u.runs)) || p.role === "paragraph") && !sectionNumber(textOf(u)) && Math.abs(p.bold - u.bold) < 0.5) {
      p.runs = tidyRuns([...p.runs, run(" "), ...u.runs]);
      if (p.full) {
        p.full = tidyRuns([...p.full, run(" "), ...u.runs]);
      }
      p.endPage = u.endPage;
      p.lastX1 = u.lastX1;
      p.fullWidth = u.fullWidth;
      p.y1 = u.y1;
      continue;
    }
    const q = out[out.length - 1];
    if (u.kind === "table" && q?.kind === "table" && u.page === (q.endPage || q.page) + 1 && u.colX.length >= 2 && u.colX.length === q.colX.length && u.colX.every((x, i) => Math.abs(x - q.colX[i]) < 8) && u.method === q.method) {
      const same = (a, b) => a.map((c) => cleanWs(runsText(c.runs))).join("|") === b.map((c) => cleanWs(runsText(c.runs))).join("|");
      q.rows.push(...same(u.rows[0], q.rows[0]) ? u.rows.slice(1) : u.rows);
      q.endPage = u.page;
      q.repeatedHeader = same(u.rows[0], q.rows[0]);
      continue;
    }
    out.push(u);
  }
  return out;
}
function markLetterhead(units) {
  const first = units.filter((u) => u.kind === "text" && u.page === 1);
  let i = first.findIndex((u) => STATE_RE.test(plainUpper(textOf(u))));
  if (i < 0) {
    return;
  }
  do {
    first[i].role = "paragraph";
    first[i].letterhead = true;
    i++;
  } while (i < first.length && (OFFICE_RE.test(plainUpper(textOf(first[i]))) || /(?:\sΚΑΙ|\sAND|,)$/u.test(plainUpper(textOf(first[i - 1])))));
}
function markTableLabels(units, body) {
  if (units.filter((u) => u.role === "heading" && u.head.number?.kind === "decimal").length < 2) {
    return;
  }
  units.forEach((u, i) => {
    if (u.role === "heading" && units[i + 1]?.kind === "table" && u.size < 1.12 * body && (!u.head.number || u.head.number.kind === "letter")) {
      u.role = "paragraph";
    }
  });
}
var meta = (text, page, confidence, source) => ({ text, page, confidence, source });
function readMetadata(units, furniture, info, flags) {
  const md = { title: null, subtitle: null, description: null, version: null, date: null, identifier: null, authority: null, pdf: info };
  const drop = /* @__PURE__ */ new Set();
  const first = units.filter((u) => u.kind === "text" && u.page === 1 && u.role !== "footnote");
  const at = first.findIndex((u) => u.role === "heading" && u.head.number && u.head.number.kind !== "letter");
  const front = at < 0 ? first : first.slice(0, at);
  const furnitureText = new Set(furniture.map((f) => fold(f.text)));
  const candidates = front.filter((u) => !u.letterhead && (u.role === "heading" || u.size > 0 && u.bold >= 0.8) && textOf(u).length <= 300 && !VERSION_LINE_RE.test(textOf(u)) && !DATE_LINE_RE.test(textOf(u)));
  const best = Math.max(0, ...candidates.map((u) => u.size));
  const lead = candidates.findIndex((u) => u.size >= best - 0.6);
  if (lead >= 0) {
    const parts = [candidates[lead]];
    for (let i = front.indexOf(parts[0]) + 1; i < front.length; i++) {
      const p = parts[parts.length - 1], u = front[i];
      if (candidates.includes(u) && Math.abs(u.size - p.size) <= 0.6 && u.y0 - p.y1 < 1.4 * u.size && !u.head?.number) {
        parts.push(u);
      } else {
        break;
      }
    }
    parts.forEach((u) => drop.add(u));
    md.title = meta(parts.map(textOf).join(" "), 1, parts[0].role === "heading" ? 0.9 : 0.6, "page_text");
    const next = front[front.indexOf(parts[parts.length - 1]) + 1];
    if (next && next.role === "heading" && next.size < best - 0.6 && !next.head.number) {
      md.subtitle = meta(textOf(next), 1, 0.7, "page_text");
      md.description = md.subtitle;
      drop.add(next);
    }
  } else if (info.title.length > 3 && !/\.(pdf|docx?|odt|indd)$/i.test(info.title) && !furnitureText.has(fold(info.title))) {
    md.title = meta(info.title, 1, 0.4, "pdf_metadata");
    flags.push({ code: "title_from_metadata", severity: "warning", page: 1, message: "No title was found on the first page. The title in the file properties was used. Check it." });
  }
  for (const u of front) {
    const t = textOf(u);
    if (drop.has(u) || t.length > 200) {
      continue;
    }
    const v = VERSION_RE.exec(t), d = ISSUE_DATE_RE.exec(t), a = AUTHORITY_RE.exec(t);
    if (v && !md.version && t.length <= 80) {
      md.version = meta(v[2], 1, 0.95, "page_text");
    }
    if ((d || DATE_LINE_RE.test(t)) && !md.date && t.length <= 80) {
      md.date = meta(d ? d[2] : t, 1, d ? 0.95 : 0.7, "page_text");
    }
    if (a && !md.authority) {
      md.authority = meta(cleanWs(a[1]), 1, 0.9, "page_text");
    }
    if (VERSION_LINE_RE.test(t) || DATE_LINE_RE.test(t) || d && cleanWs(d[0]) === t) {
      drop.add(u);
    }
  }
  for (const f of furniture) {
    const v = VERSION_RE.exec(f.text), i = IDENTIFIER_RE.exec(f.text), d = ISSUE_DATE_RE.exec(f.text);
    if (v && !md.version) {
      md.version = meta(v[2], 1, 0.9, "running_text");
    }
    if (i && !md.identifier) {
      md.identifier = meta(i[2], 1, 0.9, "running_text");
    }
    if (d && !md.date) {
      md.date = meta(d[2], 1, 0.8, "running_text");
    }
  }
  if (!md.identifier) {
    const source = [md.title?.text, ...front.filter((u) => textOf(u).length <= 80).map(textOf)].filter(Boolean).map((t) => IDENTIFIER_RE.exec(t)).find(Boolean);
    if (source) {
      md.identifier = meta(source[2], 1, 0.8, "page_text");
    }
  }
  return { md, drop };
}
function attachCaptions(units) {
  const used = /* @__PURE__ */ new Set();
  units.forEach((u, i) => {
    if (u.kind !== "table" && u.kind !== "image") {
      return;
    }
    for (const j of [i - 1, i + 1]) {
      const c = units[j];
      if (c?.kind === "text" && !used.has(c) && c.page === u.page && c.role !== "heading" && CAPTION_RE.test(textOf(c)) && textOf(c).length <= 250 && Math.min(Math.abs(u.y0 - c.y1), Math.abs(c.y0 - u.y1)) < 48) {
        u.caption = c.runs;
        used.add(c);
        return;
      }
    }
  });
  return units.filter((u) => !used.has(u));
}
function buildLists(units) {
  const out = [];
  const literal = (u) => ({ ...u, role: "paragraph", runs: u.full });
  for (let i = 0; i < units.length; ) {
    if (units[i].role !== "list_item") {
      out.push(units[i++]);
      continue;
    }
    let group = [];
    while (i < units.length && units[i].role === "list_item") {
      group.push(units[i++]);
    }
    while (group.length) {
      const base = group[0];
      const n = group.findIndex((u, k) => k > 0 && u.marker.type !== base.marker.type && u.markerX < base.markerX + 0.8 * base.size);
      const part = n < 0 ? group : group.slice(0, n);
      group = n < 0 ? [] : group.slice(n);
      out.push(...listFrom(part, literal));
    }
  }
  return out;
}
function listFrom(items, literal) {
  const nest = (list) => {
    const base = list[0].markerX, step = 0.8 * list[0].size;
    const nodes = [];
    for (const u of list) {
      const last = nodes[nodes.length - 1];
      if (last && u.markerX > base + step) {
        last.below.push(u);
      } else {
        nodes.push({ u, below: [] });
      }
    }
    return nodes;
  };
  const kindOf = (nodes) => {
    if (nodes[0].u.marker.type === "bullet") {
      return nodes.every((n) => n.u.marker.type === "bullet") ? { ordered: false, type: "1", start: 1 } : null;
    }
    for (const [type, start] of nodes[0].u.marker.options) {
      if (type !== "α" && nodes.every((n, k) => n.u.marker.options.some((o) => o[0] === type && o[1] === start + k))) {
        return { ordered: true, type, start };
      }
    }
    return null;
  };
  const build = (list) => {
    const nodes = nest(list);
    const kind = kindOf(nodes);
    if (!kind) {
      return null;
    }
    const children = nodes.map((n) => n.below.length ? build(n.below) : null);
    if (nodes.some((n, k) => n.below.length && (!children[k] || children[k].ordered !== kind.ordered || kind.ordered && (children[k].type !== kind.type || children[k].start !== 1)))) {
      return null;
    }
    return { ...kind, items: nodes.map((n, k) => ({ runs: n.u.runs, children: children[k] ? children[k].items : [], page: n.u.page })) };
  };
  const whole = build(items);
  if (whole) {
    return [{ kind: "list", page: items[0].page, ...whole }];
  }
  const out = [];
  for (const n of nest(items)) {
    const prev = out[out.length - 1];
    if (n.u.marker.type === "bullet") {
      const child = n.below.length ? build(n.below) : null;
      const plain = n.below.length && (!child || child.ordered);
      const node = { runs: n.u.runs, children: child && !plain ? child.items : [], page: n.u.page };
      if (prev?.kind === "list" && !prev.ordered && !prev.closed) {
        prev.items.push(node);
      } else {
        out.push({ kind: "list", page: n.u.page, ordered: false, type: "1", start: 1, items: [node] });
      }
      if (plain) {
        out[out.length - 1].closed = true;
        out.push(...child ? [{ kind: "list", page: n.below[0].page, ...child }] : n.below.map(literal));
      }
    } else {
      out.push(literal(n.u));
      if (n.below.length) {
        const child = build(n.below);
        out.push(...child ? [{ kind: "list", page: n.below[0].page, ...child }] : n.below.map(literal));
      }
    }
  }
  return out;
}
function linkNotes(units, notes, flags) {
  const byPage = new Map(notes.map((n) => [n.page + "|" + n.noteId, n]));
  const visit = (runs, u) => (runs || []).forEach((r) => {
    const n = r.sup && (byPage.get(u.page + "|" + r.text.trim()) || byPage.get((u.endPage || u.page) + "|" + r.text.trim()));
    if (n) {
      r.fnref = n.id;
      n.linked = true;
    }
  });
  const items = (list, u) => list.forEach((it) => {
    visit(it.runs, { page: it.page });
    items(it.children, u);
  });
  for (const u of units) {
    visit(u.runs, u);
    if (u.items) {
      items(u.items, u);
    }
    (u.rows || []).forEach((r) => r.forEach((c) => visit(c.runs, u)));
  }
  notes.filter((n) => !n.linked).forEach((n) => flags.push({ code: "footnote_unreferenced", severity: "warning", page: n.page, detail: n.noteId || "?", message: `No marker was found in the text for footnote "${n.noteId || "?"}".` }));
}
var cleanRuns = (runs) => (runs || []).map((r) => {
  const o = { text: r.text, bold: !!r.bold, italic: !!r.italic, sup: !!r.sup, href: r.href && SAFE_HREF.test(r.href) ? r.href : null };
  if (r.fnref) {
    o.fnref = r.fnref;
  }
  return o;
});
function normalize(raw, version) {
  const flags = [], removed = [];
  const sourceText = raw.pages.flatMap((p) => p.items.map((i) => i.text)).join(" ");
  const { flow: all, body } = readLayout(raw.pages, flags);
  const { flow, furniture } = stripFurniture(all, raw.pages, body, removed);
  let units = groupLines(flow, body, findHeadings(flow, body, raw.outline));
  units = joinAcrossPages(stripToc(units, removed, flags));
  markLetterhead(units);
  const { md, drop } = readMetadata(units, furniture, raw.info, flags);
  for (const u of drop) {
    if (![md.title?.text, md.subtitle?.text].some((t) => t && t.includes(textOf(u)))) {
      removed.push({ kind: "front_matter", text: textOf(u), pages: [u.page], reason: "Shown in the document details." });
    }
  }
  units = units.filter((u) => !drop.has(u));
  markTableLabels(units, body);
  const heads = units.filter((u) => u.role === "heading");
  assignLevels(heads, flags);
  const notes = units.filter((u) => u.role === "footnote");
  notes.forEach((n, i) => {
    n.id = "n" + String(i + 1).padStart(4, "0");
  });
  units = buildLists(attachCaptions(units.filter((u) => u.role !== "footnote")));
  linkNotes(units, notes, flags);
  if (units.some((u) => u.hyphen)) {
    flags.push({ code: "hyphenation_joined", severity: "info", page: units.find((u) => u.hyphen).page, message: "A hyphen at the end of a line was kept. Check for a word that was split by the layout." });
  }
  if (raw.skippedImages) {
    flags.push({ code: "images_not_copied", severity: "warning", page: 1, detail: String(raw.skippedImages), message: `${raw.skippedImages} picture(s) could not be copied. Add them from the original PDF if they matter.` });
  }
  let id = 0;
  const blocks = units.map((u) => {
    const b = { id: "b" + String(++id).padStart(4, "0"), page: u.page };
    if (u.kind === "list") {
      const map = (l) => l.map((it) => ({ runs: cleanRuns(it.runs), children: map(it.children) }));
      return { ...b, type: "list", ordered: u.ordered, list_type: u.type, start: u.start, items: map(u.items), confidence: 0.85 };
    }
    if (u.kind === "table") {
      const head = u.rows[0].every((c) => c.th || c.bold || !c.runs.length) && u.rows[0].some((c) => c.runs.length);
      if (!head) {
        flags.push({ code: "table_header_unknown", severity: "warning", page: u.page, message: "No header row was recognised in a table on this page. Set one in the editor if the first row contains column titles." });
      }
      return {
        ...b,
        type: "table",
        header_rows: head && u.rows.length > 1 ? 1 : 0,
        caption: u.caption ? cleanRuns(u.caption) : null,
        confidence: 0.85,
        rows: u.rows.map((r) => r.map((c) => ({ runs: cleanRuns(c.runs), colspan: c.colspan, rowspan: c.rowspan })))
      };
    }
    if (u.kind === "image") {
      flags.push({ code: "image_alt_missing", severity: "warning", page: u.page, message: "A picture has no text alternative. Describe it before publishing." });
      return { ...b, type: "image", file: u.file, alt: null, caption: u.caption ? cleanRuns(u.caption) : null, confidence: 0.9 };
    }
    if (u.role === "heading") {
      return { ...b, type: "heading", level: u.level, number: u.number, runs: cleanRuns(u.runs), confidence: Number(u.confidence.toFixed(2)), evidence: u.head.reasons.slice(0, 12) };
    }
    return { ...b, type: "paragraph", runs: cleanRuns(u.runs), confidence: 0.9 };
  });
  notes.forEach((n) => blocks.push({ id: n.id, page: n.page, type: "footnote", marker: n.noteId, runs: cleanRuns(n.runs), confidence: 0.8 }));
  if (!heads.length) {
    flags.push({ code: "no_headings_found", severity: "warning", page: 1, message: "No headings were found, so the table of contents will be empty." });
  }
  const { lang, mixed } = detectLanguage(sourceText);
  const count = (t) => blocks.filter((b) => b.type === t).length;
  return {
    schema_version: "1.0",
    generator: { engine: "browser-pdfjs", name: "tdp-browser-converter", version },
    source: { kind: "pdf", language: lang, mixed_language: mixed, pages: raw.pages.length, tagged: raw.tagged },
    metadata: md,
    blocks,
    removed,
    flags,
    verification: verify(sourceText, blocks, md, removed, flags, raw.pages),
    summary: { pages: raw.pages.length, headings: count("heading"), paragraphs: count("paragraph"), lists: count("list"), tables: count("table"), images: count("image"), footnotes: count("footnote") }
  };
}
function irText(blocks) {
  const out = [];
  const items = (l) => l.forEach((i) => {
    out.push(runsText(i.runs));
    items(i.children);
  });
  for (const b of blocks) {
    if (b.type === "footnote" && b.marker) {
      out.push(b.marker);
    }
    if (b.runs) {
      out.push(runsText(b.runs));
    }
    if (b.items) {
      items(b.items);
    }
    (b.rows || []).forEach((r) => r.forEach((c) => out.push(runsText(c.runs))));
    if (b.caption) {
      out.push(runsText(b.caption));
    }
  }
  return out.join("\n");
}
function verify(sourceText, blocks, md, removed, flags, pages) {
  const bag = (s) => {
    const m = /* @__PURE__ */ new Map();
    for (const c of tokens(s).join("")) {
      m.set(c, (m.get(c) || 0) + 1);
    }
    return m;
  };
  const src = bag(sourceText);
  const out = bag([irText(blocks), md.title?.source === "page_text" ? md.title.text : "", md.subtitle?.text || "", ...removed.flatMap((r) => r.pages.map(() => r.text))].join("\n"));
  let total = 0, kept = 0;
  for (const [c, n] of src) {
    total += n;
    kept += Math.min(n, out.get(c) || 0);
  }
  const coverage = total ? kept / total : 0;
  if (coverage < 0.995) {
    flags.push({ code: "partial_text", severity: "error", page: 1, detail: `${(coverage * 100).toFixed(1)}%`, message: `Only ${(coverage * 100).toFixed(1)}% of the text in the PDF could be placed in the draft. Compare it with the original before publishing.` });
  }
  return { method: "pdfjs-characters", coverage: Number(coverage.toFixed(5)), characters: total, pages: pages.length };
}

// src/convert.js
var CONVERTER_VERSION = "1.0.0";
var DEFAULT_LIMITS = { bytes: 50 * 1048576, pages: 300, chars: 5e6, images: 60, millis: 18e4 };
function checkTextLayer(raw) {
  const empty = raw.pages.filter((p) => p.items.reduce((s, i) => s + i.text.trim().length, 0) < 20);
  const letters = raw.pages.flatMap((p) => p.items.map((i) => i.text)).join("");
  const good = (letters.match(/[\p{L}\p{N}]/gu) || []).length;
  const bad = (letters.match(/[\ufffd\ue000-\uf0a6\uf0a8-\uf0b6\uf0b8-\uf0d7\uf0d9-\uf0fb\uf0fd-\uf8ff]/g) || []).length;
  if (good < 20) {
    throw new ConversionError(bad > 20 ? "UNREADABLE_TEXT" : "NO_TEXT");
  }
  if (bad > 0.1 * (good + bad)) {
    throw new ConversionError("UNREADABLE_TEXT");
  }
  const scanned = empty.filter((p) => p.pictures.some((i) => i.fullPage || (i.x1 - i.x0) * (i.y1 - i.y0) > 0.4 * p.width * p.height));
  if (scanned.length && scanned.length >= 0.5 * raw.pages.length) {
    throw new ConversionError("NO_TEXT");
  }
  return scanned.map((p) => p.page);
}
async function convert(pdfjs, bytes, { options = {}, limits = {}, progress = () => {
}, renderer = null } = {}) {
  const lim = { ...DEFAULT_LIMITS, ...limits };
  if (!bytes.length) {
    throw new ConversionError("EMPTY_FILE");
  }
  if (bytes.length > lim.bytes) {
    throw new ConversionError("FILE_TOO_LARGE");
  }
  if (!String.fromCharCode(...bytes.subarray(0, 1024)).includes("%PDF-")) {
    throw new ConversionError("NOT_PDF");
  }
  progress("reading", 0, 0);
  const raw = await extract(pdfjs, bytes, options, lim, (n, total) => progress("extracting", n, total), renderer);
  const scanned = checkTextLayer(raw);
  progress("sections", 0, 0);
  const ir = normalize(raw, CONVERTER_VERSION);
  scanned.forEach((page) => ir.flags.unshift({ code: "page_without_text", severity: "error", page, message: "This page is a picture without selectable text. Its content is NOT in the draft. Add it by hand or run OCR on the PDF first." }));
  return ir;
}

// src/worker.js
var MAX_IMAGE_SIDE = 2e3;
var OffscreenFactory = class {
  create(width, height) {
    const canvas = new OffscreenCanvas(Math.max(1, width), Math.max(1, height));
    return { canvas, context: canvas.getContext("2d") };
  }
  reset(target, width, height) {
    target.canvas.width = Math.max(1, width);
    target.canvas.height = Math.max(1, height);
  }
  destroy(target) {
    target.canvas.width = target.canvas.height = 0;
    target.canvas = target.context = null;
  }
};
var NoFilters = class {
  addFilter() {
    return "none";
  }
  addHCMFilter() {
    return "none";
  }
  addAlphaFilter() {
    return "none";
  }
  addLuminosityFilter() {
    return "none";
  }
  addKnockoutFilter() {
    return "none";
  }
  addHighlightHCMFilter() {
    return "none";
  }
  destroy() {
  }
};
function pictureRenderer(images) {
  return async (page, box, n) => {
    if (typeof OffscreenCanvas === "undefined") {
      return null;
    }
    const w = box.x1 - box.x0, h = box.y1 - box.y0;
    const scale = Math.min(2, MAX_IMAGE_SIDE / Math.max(w, h));
    const viewport = page.getViewport({ scale, offsetX: -box.x0 * scale, offsetY: -box.y0 * scale });
    const canvas = new OffscreenCanvas(Math.ceil(w * scale), Math.ceil(h * scale));
    try {
      await page.render({ canvas: null, canvasContext: canvas.getContext("2d"), viewport, background: "#ffffff" }).promise;
      const data = await (await canvas.convertToBlob({ type: "image/png" })).arrayBuffer();
      const name = `img-${String(n).padStart(4, "0")}.png`;
      images.push({ name, data });
      return name;
    } catch {
      return null;
    } finally {
      canvas.width = canvas.height = 0;
    }
  };
}
self.addEventListener("message", async (event) => {
  const { type, bytes, config } = event.data || {};
  if (type !== "convert") {
    return;
  }
  try {
    let pdfjs;
    try {
      pdfjs = await import(config.lib);
    } catch {
      throw Object.assign(new Error("library"), { code: "WORKER_MISSING" });
    }
    pdfjs.GlobalWorkerOptions.workerSrc = config.worker;
    const images = [];
    const ir = await convert(pdfjs, new Uint8Array(bytes), {
      limits: config.limits,
      renderer: pictureRenderer(images),
      progress: (stage, done, total) => self.postMessage({ type: "progress", stage, done, total }),
      options: {
        cMapUrl: config.cmaps,
        cMapPacked: true,
        standardFontDataUrl: config.fonts,
        iccUrl: config.icc,
        wasmUrl: config.wasm,
        useWorkerFetch: true,
        CanvasFactory: OffscreenFactory,
        FilterFactory: NoFilters
      }
    });
    self.postMessage({ type: "done", ir, images }, images.map((i) => i.data));
  } catch (e) {
    self.postMessage({ type: "error", code: typeof e?.code === "string" ? e.code : "READ_FAILED" });
  }
});
