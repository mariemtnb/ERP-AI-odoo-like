import { fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { I18nProvider } from "@/lib/i18n";
import { Badge } from "./badge";
import { Input } from "./input";
import { Table, TBody, Td, Th, THead } from "./table";

const rows = [
  { id: 1, name: "Café Élite", status: "Payé", day: "2026-01-10" },
  { id: 2, name: "Banque du Sud", status: "Payé", day: "2026-02-10" },
  { id: 3, name: "Atelier Bois", status: "Brouillon", day: "2026-03-10" },
  { id: 4, name: "Menuiserie", status: "Brouillon", day: "2026-04-10" },
];

function List({ filter, editable }: { filter?: boolean; editable?: boolean }) {
  return (
    <I18nProvider>
      <Table filter={filter}>
        <THead><tr><Th>Nom</Th><Th>Statut</Th><Th>Date</Th></tr></THead>
        <TBody>
          {rows.map((r) => <tr key={r.id}><Td>{editable ? <Input value={r.name} onChange={() => {}} /> : r.name}</Td><Td><Badge>{r.status}</Badge></Td><Td>{r.day}</Td></tr>)}
          <tr><Td>Total</Td><Td /><Td /></tr>
        </TBody>
      </Table>
    </I18nProvider>
  );
}
const shown = () => within(screen.getByRole("table")).getAllByRole("row").slice(1).map((r) => r.firstChild!.textContent);

describe("table filter", () => {
  beforeEach(() => localStorage.setItem("erp-lang", "en"));

  it("searches without accents and keeps the total row", () => {
    render(<List />);
    fireEvent.change(screen.getByRole("searchbox"), { target: { value: "elite cafe" } });
    expect(shown()).toEqual(["Café Élite", "Total"]);
  });
  it("offers a list for a repeated value and dates for a date column", () => {
    render(<List />);
    fireEvent.change(screen.getByLabelText("Statut"), { target: { value: "Brouillon" } });
    expect(shown()).toEqual(["Atelier Bois", "Menuiserie", "Total"]);
    fireEvent.change(screen.getByLabelText(/^Date : from/), { target: { value: "2026-04-01" } });
    expect(shown()).toEqual(["Menuiserie", "Total"]);
    expect(screen.queryByLabelText("Nom")).toBeNull();
  });
  it("stays away from tables being filled in and from tables that refuse it", () => {
    const { unmount } = render(<List editable />);
    expect(screen.queryByRole("search")).toBeNull();
    unmount();
    render(<List filter={false} />);
    expect(screen.queryByRole("search")).toBeNull();
  });
});
