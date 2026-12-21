import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { I18nProvider } from "@/lib/i18n";
import { AuthProvider } from "./AuthContext";
import LoginPage from "./LoginPage";
import * as authApi from "@/api/auth";

vi.mock("@/api/auth", async (orig) => ({
  ...(await orig<typeof import("@/api/auth")>()),
  login: vi.fn(),
  twoFactorChallenge: vi.fn(),
  getMe: vi.fn(),
}));

const user = { id: 1, email: "a@b.c", first_name: "A", last_name: "", role: "admin" as const, is_active: true };

function renderLogin() {
  localStorage.setItem("erp-lang", "en");
  return render(
    <I18nProvider>
      <AuthProvider>
        <MemoryRouter initialEntries={["/login"]}>
          <Routes>
            <Route path="/login" element={<LoginPage />} />
            <Route path="/" element={<p>dashboard</p>} />
          </Routes>
        </MemoryRouter>
      </AuthProvider>
    </I18nProvider>,
  );
}

async function signIn() {
  const ui = userEvent.setup();
  await ui.type(screen.getByLabelText(/email/i), "a@b.c");
  await ui.type(screen.getByLabelText(/^password/i), "secret");
  await ui.click(screen.getByRole("button", { name: /sign in/i }));
  return ui;
}

describe("LoginPage", () => {
  beforeEach(() => vi.clearAllMocks());

  it("goes straight to the dashboard without two-factor login", async () => {
    vi.mocked(authApi.login).mockResolvedValue({ user });
    renderLogin();
    await signIn();
    expect(await screen.findByText("dashboard")).toBeInTheDocument();
    expect(authApi.login).toHaveBeenCalledWith("a@b.c", "secret");
  });

  it("asks for the authenticator code, then signs in", async () => {
    vi.mocked(authApi.login).mockResolvedValue({ challenge: "ticket" });
    vi.mocked(authApi.twoFactorChallenge).mockResolvedValue(user);
    renderLogin();
    const ui = await signIn();

    const code = await screen.findByLabelText(/authenticator app/i);
    await ui.type(code, "123456");
    await ui.click(screen.getByRole("button", { name: /verify/i }));
    expect(await screen.findByText("dashboard")).toBeInTheDocument();
    expect(authApi.twoFactorChallenge).toHaveBeenCalledWith("ticket", { code: "123456" });
  });

  it("can use a recovery code and shows a wrong code", async () => {
    vi.mocked(authApi.login).mockResolvedValue({ challenge: "ticket" });
    vi.mocked(authApi.twoFactorChallenge).mockRejectedValue({ response: { status: 422 } });
    renderLogin();
    const ui = await signIn();

    await ui.click(await screen.findByRole("button", { name: /recovery code/i }));
    await ui.type(screen.getByLabelText(/recovery code/i), "ABCD-EFGH");
    await ui.click(screen.getByRole("button", { name: /verify/i }));
    expect(await screen.findByText(/not valid/i)).toBeInTheDocument();
    expect(authApi.twoFactorChallenge).toHaveBeenCalledWith("ticket", { recovery_code: "ABCD-EFGH" });
  });

  it("shows wrong credentials", async () => {
    vi.mocked(authApi.login).mockRejectedValue({ response: { status: 401 } });
    renderLogin();
    await signIn();
    expect(await screen.findByRole("button", { name: /sign in/i })).toBeInTheDocument();
    expect(screen.queryByLabelText(/authenticator app/i)).not.toBeInTheDocument();
  });
});
