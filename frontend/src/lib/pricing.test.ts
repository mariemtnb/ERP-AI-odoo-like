import { describe, expect, it } from "vitest";
import { analyse, priceFor, toHt, toTtc } from "./pricing";

const vat19 = { vat: 19, fodec: 0, duty: 0 };

describe("selling price", () => {
  it("adds the margin, then the taxes", () => {
    expect(priceFor(100, 25, vat19)).toBe(148.75);
    // FODEC 1 % is part of the TVA base: 125 × 1.01 × 1.19
    expect(priceFor(100, 25, { vat: 19, fodec: 1, duty: 0 })).toBeCloseTo(150.2375, 2);
  });
  it("rounds up, and leaves an exact price alone", () => {
    expect(priceFor(100, 25, vat19, 1)).toBe(149);
    expect(priceFor(100, 0, { vat: 0, fodec: 0, duty: 0 }, 0.1)).toBe(100);
  });
  it("finds the margin back from a typed price", () => {
    const a = analyse(100, 148.75, vat19);
    expect(a.margin).toBeCloseTo(25);
    expect(a.markRate).toBeCloseTo(20);
    expect(a.breakEven).toBe(119);
    expect(analyse(0, 10, vat19).margin).toBeNull();
    expect(toHt(toTtc(80, vat19), vat19)).toBeCloseTo(80);
  });
});
