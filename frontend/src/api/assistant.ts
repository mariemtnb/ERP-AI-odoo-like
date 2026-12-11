import { api, BASE_URL, tokens } from "./client";

export interface ChatMessage {
  id: number;
  role: "user" | "assistant";
  content: string;
  tool_calls: { name: string; args: Record<string, unknown> }[] | null;
  pending_action: { action: string; details: Record<string, unknown> } | null;
  created_at: string;
}

export interface ChatResponse {
  conversation_id: number;
  type: "message" | "confirmation_required";
  message: ChatMessage;
}

export async function sendMessage(message: string, conversationId?: number) {
  const { data } = await api.post<ChatResponse>("/agent/chat/", {
    message,
    conversation_id: conversationId,
  });
  return data;
}

export async function sendApproval(conversationId: number, approve: boolean) {
  const { data } = await api.post<ChatResponse>("/agent/chat/", {
    conversation_id: conversationId,
    approve,
  });
  return data;
}

/** Events of the streaming endpoint (one JSON object per line). */
export type StreamEvent =
  | { type: "start"; conversation_id: number }
  | { type: "tool"; name: string }
  | { type: "token"; text: string }
  | { type: "error"; detail: string }
  | {
      type: "final";
      conversation_id: number;
      response_type: ChatResponse["type"];
      message: ChatMessage;
    };

export interface StreamBody {
  message?: string;
  approve?: boolean;
  conversation_id?: number;
}

async function openStream(body: StreamBody, signal?: AbortSignal) {
  return fetch(`${BASE_URL}/agent/chat/stream/`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/x-ndjson",
      ...(tokens.access ? { Authorization: `Bearer ${tokens.access}` } : {}),
    },
    body: JSON.stringify(body),
    signal,
  });
}

/**
 * Send a message (or an approval) and receive the answer as it is written.
 * axios cannot read a response progressively in the browser, so this uses
 * fetch; an expired access token is renewed through the axios interceptor
 * (a cheap /auth/me call) and the request is retried once.
 */
export async function streamChat(
  body: StreamBody,
  onEvent: (e: StreamEvent) => void,
  signal?: AbortSignal
): Promise<void> {
  let res = await openStream(body, signal);
  if (res.status === 401) {
    await api.get("/auth/me/");
    res = await openStream(body, signal);
  }
  if (!res.ok || !res.body) {
    let detail = `HTTP ${res.status}`;
    try {
      detail = (await res.json()).detail ?? detail;
    } catch {
      /* not JSON */
    }
    throw new Error(detail);
  }

  const reader = res.body.getReader();
  const decoder = new TextDecoder();
  let buffer = "";
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true });
    let nl: number;
    while ((nl = buffer.indexOf("\n")) >= 0) {
      const line = buffer.slice(0, nl).trim();
      buffer = buffer.slice(nl + 1);
      if (line) onEvent(JSON.parse(line) as StreamEvent);
    }
  }
  if (buffer.trim()) onEvent(JSON.parse(buffer) as StreamEvent);
}
