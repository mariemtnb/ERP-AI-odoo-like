import { fireEvent, render, screen } from "@testing-library/react";
import { expect, test, vi } from "vitest";
import { Button } from "./button";

test("the second click of a double click does not save twice", () => {
  const save = vi.fn((e) => e.preventDefault());
  const act = vi.fn();
  const plain = vi.fn();
  render(<><form onSubmit={save}><Button type="submit">Save</Button></form><Button loading={false} onClick={act}>Act</Button><Button onClick={plain}>Next</Button></>);
  for (const name of ["Save", "Act", "Next"]) for (const detail of [1, 2]) fireEvent.click(screen.getByRole("button", { name }), { detail });
  expect(save).toHaveBeenCalledTimes(1);
  expect(act).toHaveBeenCalledTimes(1);
  expect(plain).toHaveBeenCalledTimes(2); // stepping through pages quickly still works
});
