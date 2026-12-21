import { describe, expect, it } from "vitest";
import { formatTnd } from "./tnLabels";

describe("formatTnd", () => {
  // Intl separators vary (narrow no-break space in fr), so compare digits only.
  const digits = (s: string) => s.replace(/[^\d,.-]/g, "");

  it("always shows the three millime decimals", () => {
    expect(digits(formatTnd(1))).toBe("1,000");
    expect(digits(formatTnd("322.2"))).toBe("322,200");
    expect(formatTnd(5)).toMatch(/TND$/);
  });

  it("groups thousands and keeps negatives", () => {
    expect(digits(formatTnd(-5245.933))).toBe("-5245,933");
    expect(formatTnd(1234567.5)).toMatch(/^1\D234\D567,500 TND$/);
  });

  it("shows a dash for what is not a number", () => {
    expect(formatTnd("abc")).toBe("—");
  });
});
