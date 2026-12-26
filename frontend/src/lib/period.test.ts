import { describe, expect, it } from "vitest";
import { isoDay } from "./dates";
import { endOf, monthOf, paramsOf, previous, quarterOf, step, yearOf, allTime } from "./period";

describe("periods", () => {
  it("gives whole months, quarters and years, in local time", () => {
    expect(monthOf(2026, 2)).toMatchObject({ from: "2026-02-01", to: "2026-02-28" });
    expect(monthOf(2028, 2).to).toBe("2028-02-29");
    expect(quarterOf(2026, 4)).toMatchObject({ from: "2026-10-01", to: "2026-12-31" });
    expect(yearOf(2025)).toMatchObject({ from: "2025-01-01", to: "2025-12-31" });
    expect(isoDay(new Date(2026, 0, 1, 0, 0))).toBe("2026-01-01");
  });

  it("moves to the period before or after", () => {
    expect(step(monthOf(2026, 1), -1).from).toBe("2025-12-01");
    expect(step(monthOf(2025, 12), 1).from).toBe("2026-01-01");
    expect(step(quarterOf(2026, 1), -1)).toMatchObject({ from: "2025-10-01", to: "2025-12-31" });
    expect(step(quarterOf(2025, 4), 1).from).toBe("2026-01-01");
    expect(step({ mode: "dates", from: "2026-03-01", to: "2026-03-10" }, -1)).toMatchObject({ from: "2026-02-19", to: "2026-02-28" });
  });

  it("compares a running period with the same number of days", () => {
    expect(previous(monthOf(2026, 5), "2026-05-10")).toMatchObject({ from: "2026-04-01", to: "2026-04-10" });
    expect(previous(monthOf(2026, 3), "2026-03-31")).toMatchObject({ from: "2026-02-01", to: "2026-02-28" });
    expect(previous(monthOf(2026, 3), "2026-05-10")).toMatchObject({ from: "2026-02-01", to: "2026-02-28" });
    expect(previous(yearOf(2026), "2026-01-31")).toMatchObject({ from: "2025-01-01", to: "2025-01-31" });
  });

  it("asks for no dates when everything is wanted", () => {
    expect(paramsOf(allTime)).toEqual({});
    expect(endOf(monthOf(2026, 3), "2026-05-10")).toBe("2026-03-31");
    expect(endOf(monthOf(2026, 5), "2026-05-10")).toBe("2026-05-10");
  });
});
