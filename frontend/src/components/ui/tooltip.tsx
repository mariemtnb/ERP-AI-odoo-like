import { type ReactNode } from "react";
import { cn } from "@/lib/utils";

/** An explanation for one control, drawn by HelpLayer like all the others. */
export function Tooltip({ label, children, className }: { label: string; children: ReactNode; className?: string }) {
  return <span data-tip={label} className={cn("inline-flex", className)}>{children}</span>;
}
