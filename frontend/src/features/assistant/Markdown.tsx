/**
 * Minimal Markdown renderer for assistant answers.
 *
 * Supports what the agent is told to write: headings, paragraphs, bullet and
 * numbered lists, tables, block quotes, fenced code, rules, and inline
 * **bold**, *italic*, `code` and [links](https://…). It builds React elements
 * directly — never HTML strings — so model output cannot inject markup.
 * Deliberately tolerant: it also renders a half-written answer while tokens
 * are still streaming in.
 */
import { Fragment, type ReactNode } from "react";
import { cn } from "@/lib/utils";

type Block =
  | { kind: "heading"; level: number; text: string }
  | { kind: "paragraph"; text: string }
  | { kind: "list"; ordered: boolean; items: string[] }
  | { kind: "table"; head: string[]; align: ("left" | "right" | "center")[]; rows: string[][] }
  | { kind: "quote"; text: string }
  | { kind: "code"; text: string }
  | { kind: "rule" };

const BULLET = /^\s*[-*•]\s+(.*)$/;
const ORDERED = /^\s*\d+[.)]\s+(.*)$/;
const HEADING = /^(#{1,4})\s+(.*)$/;
const TABLE_SEP = /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/;

function cells(line: string): string[] {
  return line.trim().replace(/^\|/, "").replace(/\|$/, "").split("|").map((c) => c.trim());
}

function parse(src: string): Block[] {
  const lines = src.replace(/\r\n/g, "\n").split("\n");
  const blocks: Block[] = [];
  let i = 0;
  while (i < lines.length) {
    const line = lines[i];
    if (!line.trim()) {
      i++;
      continue;
    }
    if (line.trim().startsWith("```")) {
      const body: string[] = [];
      i++;
      while (i < lines.length && !lines[i].trim().startsWith("```")) body.push(lines[i++]);
      i++;
      blocks.push({ kind: "code", text: body.join("\n") });
      continue;
    }
    const h = HEADING.exec(line);
    if (h) {
      blocks.push({ kind: "heading", level: h[1].length, text: h[2].replace(/\s*#+\s*$/, "") });
      i++;
      continue;
    }
    if (/^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
      blocks.push({ kind: "rule" });
      i++;
      continue;
    }
    if (line.includes("|") && i + 1 < lines.length && TABLE_SEP.test(lines[i + 1])) {
      const head = cells(line);
      const align = cells(lines[i + 1]).map((c) =>
        c.startsWith(":") && c.endsWith(":") ? "center" : c.endsWith(":") ? "right" : "left"
      ) as ("left" | "right" | "center")[];
      i += 2;
      const rows: string[][] = [];
      while (i < lines.length && lines[i].includes("|") && lines[i].trim()) rows.push(cells(lines[i++]));
      blocks.push({ kind: "table", head, align, rows });
      continue;
    }
    if (BULLET.test(line) || ORDERED.test(line)) {
      const ordered = !BULLET.test(line);
      const re = ordered ? ORDERED : BULLET;
      const items: string[] = [];
      while (i < lines.length) {
        const m = re.exec(lines[i]);
        if (m) items.push(m[1]);
        else if (lines[i].trim() && /^\s{2,}/.test(lines[i]) && items.length) items[items.length - 1] += " " + lines[i].trim();
        else break;
        i++;
      }
      blocks.push({ kind: "list", ordered, items });
      continue;
    }
    if (line.startsWith(">")) {
      const body: string[] = [];
      while (i < lines.length && lines[i].startsWith(">")) body.push(lines[i++].replace(/^>\s?/, ""));
      blocks.push({ kind: "quote", text: body.join(" ") });
      continue;
    }
    const para: string[] = [];
    while (
      i < lines.length &&
      lines[i].trim() &&
      !HEADING.test(lines[i]) &&
      !BULLET.test(lines[i]) &&
      !ORDERED.test(lines[i]) &&
      !lines[i].trim().startsWith("```") &&
      !(lines[i].includes("|") && i + 1 < lines.length && TABLE_SEP.test(lines[i + 1]))
    ) {
      para.push(lines[i++]);
    }
    blocks.push({ kind: "paragraph", text: para.join("\n") });
  }
  return blocks;
}

const INLINE = /(\*\*[^*]+\*\*|__[^_]+__|`[^`]+`|\[[^\]]+\]\([^)\s]+\)|\*[^*\s][^*]*\*|_[^_\s][^_]*_)/g;

function inline(text: string): ReactNode[] {
  const out: ReactNode[] = [];
  let last = 0;
  let k = 0;
  for (const m of text.matchAll(INLINE)) {
    const tok = m[0];
    const at = m.index ?? 0;
    if (at > last) out.push(text.slice(last, at));
    if (tok.startsWith("**") || tok.startsWith("__")) {
      out.push(<strong key={k++} className="font-semibold text-text">{inline(tok.slice(2, -2))}</strong>);
    } else if (tok.startsWith("`")) {
      out.push(
        <code key={k++} className="rounded bg-surface-2 px-1 py-0.5 font-mono text-[0.85em]">
          {tok.slice(1, -1)}
        </code>
      );
    } else if (tok.startsWith("[")) {
      const [, label, href] = /^\[([^\]]+)\]\(([^)]+)\)$/.exec(tok) ?? [];
      out.push(
        /^https?:\/\//.test(href ?? "") ? (
          <a key={k++} href={href} target="_blank" rel="noreferrer" className="text-accent-strong underline underline-offset-2">
            {label}
          </a>
        ) : (
          label
        )
      );
    } else {
      out.push(<em key={k++}>{inline(tok.slice(1, -1))}</em>);
    }
    last = at + tok.length;
  }
  if (last < text.length) out.push(text.slice(last));
  // Line breaks inside a paragraph.
  return out.flatMap((node, idx): ReactNode[] =>
    typeof node === "string"
      ? node.split("\n").map((part, j, arr) => (
          <Fragment key={`${idx}-${j}`}>
            {part}
            {j < arr.length - 1 && <br />}
          </Fragment>
        ))
      : [node]
  );
}

const NUMERIC = /^[-+]?[\d\s.,  ]+(%|\s?[A-Z]{3})?$/;

export function Markdown({ text, className }: { text: string; className?: string }) {
  const blocks = parse(text);
  return (
    <div className={cn("space-y-3 text-[14.5px] leading-[1.7] text-text-2", className)}>
      {blocks.map((b, i) => {
        switch (b.kind) {
          case "heading":
            return (
              <p
                key={i}
                className={cn(
                  "font-semibold tracking-tight text-text",
                  b.level <= 2 ? "pt-1 text-base" : "pt-1 text-[15px]"
                )}
              >
                {inline(b.text)}
              </p>
            );
          case "paragraph":
            return <p key={i}>{inline(b.text)}</p>;
          case "list": {
            const Tag = b.ordered ? "ol" : "ul";
            return (
              <Tag
                key={i}
                className={cn("space-y-1.5 ps-5", b.ordered ? "list-decimal" : "list-disc marker:text-accent-strong")}
              >
                {b.items.map((it, j) => (
                  <li key={j} className="ps-1">
                    {inline(it)}
                  </li>
                ))}
              </Tag>
            );
          }
          case "table": {
            // A column whose cells are all numbers is right-aligned, header included.
            const align = b.head.map((_, j) =>
              b.align[j] !== "left"
                ? b.align[j]
                : b.rows.length && b.rows.every((r) => NUMERIC.test((r[j] ?? "").replace(/\*/g, "")))
                  ? "right"
                  : undefined
            );
            return (
              <div key={i} className="overflow-x-auto rounded-lg ring-1 ring-inset ring-stroke">
                <table className="w-full border-collapse text-[13.5px]">
                  <thead>
                    <tr className="bg-surface-2">
                      {b.head.map((h, j) => (
                        <th
                          key={j}
                          className="px-3 py-2 text-start text-[12px] font-semibold uppercase tracking-wide text-text-3"
                          style={{ textAlign: align[j] }}
                        >
                          {inline(h)}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {b.rows.map((r, j) => (
                      <tr key={j} className="border-t border-stroke-soft">
                        {r.map((c, n) => (
                          <td
                            key={n}
                            className={cn("px-3 py-2 align-top text-text-2", NUMERIC.test(c) && "tabular-nums", c.length <= 14 && "whitespace-nowrap")}
                            style={{ textAlign: align[n] }}
                          >
                            {inline(c)}
                          </td>
                        ))}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            );
          }
          case "quote":
            return (
              <blockquote key={i} className="border-s-2 border-accent/50 ps-3 text-text-3">
                {inline(b.text)}
              </blockquote>
            );
          case "code":
            return (
              <pre key={i} className="overflow-x-auto rounded-lg bg-surface-2 p-3 font-mono text-[12.5px] leading-relaxed">
                {b.text}
              </pre>
            );
          case "rule":
            return <hr key={i} className="border-stroke" />;
        }
      })}
    </div>
  );
}
