import { describe, expect, it } from "vitest";
import { fixLayout } from "./scanner";

describe("fixLayout", () => {
  it("reads digits typed on an AZERTY keyboard", () => {
    expect(fixLayout("éàààààààà&\"èç")).toBe("2000000001379");
  });
  it("leaves other codes alone", () => {
    expect(fixLayout("4006381333931")).toBe("4006381333931");
    expect(fixLayout("BEV-001")).toBe("BEV-001");
    expect(fixLayout("é-è")).toBe("é-è");
  });
});
