import { api, tokens } from "./client";
import type { User } from "@/types";

/** The signed-in user, or a challenge when two-factor login asks for a code. */
export type LoginResult = { user: User } | { challenge: string };

export async function login(email: string, password: string): Promise<LoginResult> {
  const { data } = await api.post("/auth/login/", { email, password });
  if (data.two_factor_required) return { challenge: data.challenge as string };
  tokens.set(data.access, data.refresh);
  return { user: await getMe() };
}

export async function twoFactorChallenge(challenge: string, input: { code?: string; recovery_code?: string }): Promise<User> {
  const { data } = await api.post("/auth/two-factor-challenge/", { challenge, ...input });
  tokens.set(data.access, data.refresh);
  return getMe();
}

export const twoFactorStatus = async () =>
  (await api.get<{ enabled: boolean; pending: boolean; recovery_codes_left: number }>("/auth/two-factor/")).data;
export const twoFactorSetup = async (password: string) =>
  (await api.post<{ secret: string; uri: string; qr_svg: string }>("/auth/two-factor/setup/", { password })).data;
export const twoFactorConfirm = async (code: string) =>
  (await api.post<{ recovery_codes: string[] }>("/auth/two-factor/confirm/", { code })).data;
export const twoFactorRecoveryCodes = async (password: string) =>
  (await api.post<{ recovery_codes: string[] }>("/auth/two-factor/recovery-codes/", { password })).data;
export const twoFactorDisable = async (password: string) => (await api.post("/auth/two-factor/disable/", { password })).data;

export interface RegisterInput {
  first_name: string;
  last_name?: string;
  email: string;
  password: string;
}

export async function register(input: RegisterInput): Promise<User> {
  const { data } = await api.post("/auth/register/", input);
  tokens.set(data.access, data.refresh);
  return getMe();
}

export async function getMe(): Promise<User> {
  const { data } = await api.get<User>("/auth/me/");
  return data;
}

export async function logout() {
  try {
    if (tokens.refresh) await api.post("/auth/logout/", { refresh: tokens.refresh });
  } finally {
    tokens.clear();
  }
}

export async function updateProfile(input: {
  first_name?: string;
  last_name?: string;
  email?: string;
  current_password?: string;
}): Promise<User> {
  const { data } = await api.patch<User>("/auth/profile/", input);
  return data;
}

export async function changePassword(current_password: string, new_password: string) {
  const { data } = await api.post<{ detail: string }>("/auth/change-password/", {
    current_password,
    new_password,
  });
  return data;
}

export async function forgotPassword(email: string) {
  const { data } = await api.post<{ detail: string; dev_token: string | null }>(
    "/auth/forgot-password/",
    { email }
  );
  return data;
}

export async function resetPassword(email: string, token: string, new_password: string) {
  const { data } = await api.post<{ detail: string }>("/auth/reset-password/", {
    email,
    token,
    new_password,
  });
  return data;
}
