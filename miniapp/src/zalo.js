export function normalizeZaloPhone(raw) {
  const digits = String(raw || "").replace(/\D/g, "");
  if (digits.length === 11 && digits.startsWith("84")) return `0${digits.slice(2)}`;
  if (digits.length === 12 && digits.startsWith("084")) return `0${digits.slice(3)}`;
  return digits;
}

export async function exchangePhone({ code, accessToken, apiBase }) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 10000);
  try {
    const res = await fetch(`${apiBase}/wp-json/oscar/v1/zalo/phone`, {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ code, access_token: accessToken }),
      signal: controller.signal,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.phone) {
      throw new Error(`${data.error || "no_phone"}${data.zalo ? `:${data.zalo}` : ""}`);
    }
    return normalizeZaloPhone(data.phone);
  } finally {
    clearTimeout(timer);
  }
}
