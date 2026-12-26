import {
  cloneElement,
  Fragment,
  isValidElement,
  useContext,
  type HTMLAttributes,
  type ReactElement,
  type ReactNode,
  type TdHTMLAttributes,
  type ThHTMLAttributes,
} from "react";
import { useI18n } from "@/lib/i18n";
import { cn } from "@/lib/utils";
import { InDialog } from "./in-dialog";
import { useTableFilter } from "./table-filter";

/* Borderless data tables: separation via row hover + hairline dividers,
   sticky header, comfortable 52px rows, tabular numerals. */

/**
 * Every list can be searched and narrowed down, on any page: see table-filter.
 * `filter={false}` is for a page with its own criteria, or a table that is a calculation.
 */
export function Table({ className, filter = true, children, ...props }: HTMLAttributes<HTMLTableElement> & { filter?: boolean }) {
  const { t } = useI18n();
  const parts = (Array.isArray(children) ? children : [children]) as ReactNode[];
  const find = (type: unknown) => parts.find((c): c is ReactElement<{ children?: ReactNode }> => isValidElement(c) && c.type === type);
  const head = find(THead);
  const body = find(TBody);
  // In a dialog the space is short: only long lists get the criteria.
  const inDialog = useContext(InDialog);
  const f = useTableFilter(head, body?.props.children, filter ? (inDialog ? 10 : 2) : Infinity);
  return (
    <div>
      {f.bar}
      <div className="relative w-full overflow-auto rounded-xl bg-surface shadow-2 ring-1 ring-inset ring-white/[0.045]">
        <table className={cn("w-full text-sm", className)} {...props}>
          {f.bar ? parts.map((c, i) => <Fragment key={i}>{c === body ? cloneElement(body!, {}, f.body) : c}</Fragment>) : children}
        </table>
        {f.empty && <p className="p-6 text-center text-sm text-text-3">{t("lst.noMatch")}</p>}
      </div>
    </div>
  );
}

export function THead(props: HTMLAttributes<HTMLTableSectionElement>) {
  return (
    <thead
      className="sticky top-0 z-10 bg-surface/95 text-left backdrop-blur-sm
                 [&_tr]:shadow-[inset_0_-1px_0_hsl(var(--stroke-soft))]"
      {...props}
    />
  );
}

export function TBody(props: HTMLAttributes<HTMLTableSectionElement>) {
  return (
    <tbody
      className="[&_tr]:transition-colors [&_tr]:duration-150
                 [&_tr:hover]:bg-white/[0.025]
                 [&_tr+tr]:shadow-[inset_0_1px_0_hsl(var(--stroke-soft)/0.6)]"
      {...props}
    />
  );
}

export function Th({ className, ...props }: ThHTMLAttributes<HTMLTableCellElement>) {
  return (
    <th
      className={cn(
        "px-5 py-3.5 text-[11px] font-semibold uppercase tracking-[0.08em] text-text-3",
        className
      )}
      {...props}
    />
  );
}

export function Td({ className, ...props }: TdHTMLAttributes<HTMLTableCellElement>) {
  return (
    <td
      className={cn("tnum px-5 py-3.5 align-middle text-text-2", className)}
      {...props}
    />
  );
}
