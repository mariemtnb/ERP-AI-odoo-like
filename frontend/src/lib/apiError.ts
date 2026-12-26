/** The readable part of a failed request: the server's message, or the fallback. */
export function apiError(e: unknown, fallback: string): string {
  const d = (e as { response?: { data?: any } })?.response?.data;
  if (!d) return fallback;
  if (typeof d === "string") return d.length < 300 && !d.includes("<") ? d : fallback;
  if (typeof d.detail === "string") return d.detail;
  const lists = Object.values(d.errors ?? d).flat().filter((x) => typeof x === "string");
  return lists.length ? lists.join(" ") : fallback;
}
