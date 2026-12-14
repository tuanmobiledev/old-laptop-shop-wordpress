import { useEffect, useState } from "react";
import { getAccessToken, getPhoneNumber, getUserInfo, openChat } from "zmp-sdk";
import { daysLeft, formatDate, normalizePhone } from "./format.js";
import { exchangePhone } from "./zalo.js";

const API_BASE = (import.meta.env.VITE_API_BASE || "https://maytinhthuduc.com").replace(/\/$/, "");
const OA_ID = import.meta.env.VITE_ZALO_OA_ID || "";
const HOTLINE = "0984.496.260";
const POLICY_URL = "https://maytinhthuduc.com/#policy-data";

const TABS = [
  { key: "serial", label: "Số serial", hint: "Serial in trên thân máy hoặc tem bảo hành." },
  { key: "phone", label: "Số điện thoại", hint: "Số điện thoại đã dùng khi mua tại cửa hàng." },
];

async function lookup(params) {
  const query = new URLSearchParams(params).toString();
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 15000);
  try {
    const res = await fetch(`${API_BASE}/wp-json/oscar/v1/warranty?${query}`, {
      signal: controller.signal,
      headers: { Accept: "application/json" },
    });
    const data = await res.json().catch(() => ({}));
    if (res.status === 429) return { error: "Bạn đã tra quá nhiều lần. Vui lòng thử lại sau 10 phút." };
    if (!res.ok) return { error: "Chưa tra được dữ liệu bảo hành. Vui lòng gọi hotline để được kiểm tra." };
    return { items: Array.isArray(data.items) ? data.items : [] };
  } catch {
    return { error: "Không kết nối được. Kiểm tra mạng rồi thử lại." };
  } finally {
    clearTimeout(timer);
  }
}

function ShieldIcon() {
  return (
    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
      <path d="M12 3 5 6v6c0 4.4 3 8 7 9 4-1 7-4.6 7-9V6l-7-3Z" strokeLinejoin="round" />
      <path d="m9 12 2 2 4-4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function ChatIcon() {
  return (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
      <path d="M21 12a8 8 0 0 1-8 8H6l-3 2 1-4.5A8 8 0 1 1 21 12Z" strokeLinejoin="round" />
    </svg>
  );
}

function ResultCard({ item }) {
  const days = daysLeft(item.warrantyUntil);
  const status = item.warrantyUntil ? (item.active ? "active" : "expired") : "unknown";
  const statusLabel = { active: "Còn bảo hành", expired: "Hết bảo hành", unknown: "Chưa có hạn bảo hành" }[status];

  return (
    <article className="result">
      <header className="result-head">
        <div>
          <p className="result-label">Sản phẩm</p>
          <h3>{item.product || "Laptop OSCAR"}</h3>
        </div>
        <span className={`pill pill-${status}`}>{statusLabel}</span>
      </header>

      <dl className="result-grid">
        <div>
          <dt>Serial</dt>
          <dd>{item.serial || "—"}</dd>
        </div>
        <div>
          <dt>Ngày mua</dt>
          <dd>{formatDate(item.boughtAt) || "—"}</dd>
        </div>
        <div>
          <dt>Thời hạn</dt>
          <dd>{item.months ? `${item.months} tháng` : "—"}</dd>
        </div>
        <div>
          <dt>Hết hạn</dt>
          <dd>{formatDate(item.warrantyUntil) || "—"}</dd>
        </div>
      </dl>

      {status === "active" && days !== null && (
        <p className={`result-note ${days <= 30 ? "is-warning" : ""}`}>
          {days <= 30 ? `Sắp hết hạn — còn ${days} ngày.` : `Còn ${days} ngày bảo hành.`}
        </p>
      )}
      {status === "expired" && days !== null && (
        <p className="result-note">Đã hết hạn {Math.abs(days)} ngày. Cửa hàng vẫn hỗ trợ kiểm tra và sửa chữa có phí.</p>
      )}
      {status === "unknown" && (
        <p className="result-note">Chưa có ngày hết hạn trong hệ thống. Gọi hotline để đối chiếu phiếu mua hàng.</p>
      )}
    </article>
  );
}

export default function App() {
  const [tab, setTab] = useState("phone");
  const [serial, setSerial] = useState("");
  const [phone, setPhone] = useState("");
  const [loading, setLoading] = useState(false);
  const [items, setItems] = useState(null);
  const [error, setError] = useState("");
  const [searched, setSearched] = useState("");
  const [zaloStatus, setZaloStatus] = useState("idle");
  const [zaloMeta, setZaloMeta] = useState(null);

  const activeTab = TABS.find((item) => item.key === tab);

  useEffect(() => {
    if (!window.ZaloJavaScriptInterface) return;
    let cancelled = false;

    async function run() {
      setZaloStatus("trying");
      try {
        const { token } = await getPhoneNumber();
        const { accessToken } = await getAccessToken();
        const value = await exchangePhone({ code: token, accessToken, apiBase: API_BASE });
        if (cancelled) return;

        let id = "";
        let name = "";
        try {
          const info = await getUserInfo({ autoRequestPermission: true });
          id = info?.userInfo?.id || "";
          name = info?.userInfo?.name || "";
        } catch {
          // Tên Zalo là tuỳ chọn.
        }
        if (cancelled) return;

        setPhone(value);
        setZaloMeta({ phone: value, id, name });
        setZaloStatus("done");
        setSearched(value);
        setLoading(true);
        const result = await lookup({ phone: value, source: "zalo", zalo_user_id: id, display_name: name });
        if (cancelled) return;
        setLoading(false);
        if (result.error) setError(result.error);
        else setItems(result.items);
      } catch {
        if (!cancelled) setZaloStatus("failed");
      }
    }

    run();
    return () => {
      cancelled = true;
    };
  }, []);

  async function onSubmit(event) {
    event.preventDefault();
    if (loading) return;
    setError("");
    setItems(null);

    const params = {};
    if (tab === "serial") {
      const value = serial.trim().toUpperCase();
      if (value.length < 5) {
        setError("Nhập serial dài ít nhất 5 ký tự.");
        return;
      }
      params.serial = value;
      params.source = "serial";
      setSearched(value);
    } else {
      const value = normalizePhone(phone);
      if (!/^0\d{9}$/.test(value)) {
        setError("Nhập số điện thoại 10 số, ví dụ 0984496260.");
        return;
      }
      params.phone = value;
      params.source = zaloMeta && zaloMeta.phone === value ? "zalo" : "manual";
      if (zaloMeta && zaloMeta.phone === value) {
        params.zalo_user_id = zaloMeta.id;
        params.display_name = zaloMeta.name;
      }
      setSearched(value);
    }

    setLoading(true);
    const result = await lookup(params);
    setLoading(false);

    if (result.error) {
      setError(result.error);
      return;
    }
    setItems(result.items);
  }

  function switchTab(key) {
    setTab(key);
    setItems(null);
    setError("");
    setSearched("");
  }

  function openSupport() {
    const message = searched ? `Tôi cần hỗ trợ bảo hành cho máy serial ${searched}.` : "Tôi cần hỗ trợ bảo hành.";
    if (!OA_ID) return;
    try {
      Promise.resolve(openChat({ type: "oa", id: OA_ID, message })).catch(() => {});
    } catch {
      // openChat only works inside Zalo.
    }
  }

  return (
    <main className="app">
      <section className="hero">
        <span className="eyebrow">
          <ShieldIcon /> Laptop OSCAR Thủ Đức
        </span>
        <h1>Kiểm tra bảo hành</h1>
        <p>Tra theo serial trên máy hoặc số điện thoại đã dùng khi mua. Không cần giữ tem giấy.</p>
      </section>

      <form className="card form" onSubmit={onSubmit}>
        <div className="tabs" role="tablist" aria-label="Cách tra cứu">
          {TABS.map((item) => (
            <button
              key={item.key}
              type="button"
              role="tab"
              aria-selected={tab === item.key}
              className={tab === item.key ? "active" : ""}
              onClick={() => switchTab(item.key)}
            >
              {item.label}
            </button>
          ))}
        </div>

        {zaloStatus === "trying" && <p className="hint zalo-state">Đang lấy số điện thoại từ Zalo…</p>}
        {zaloStatus === "failed" && (
          <p className="hint zalo-state">Không lấy được số từ Zalo. Nhập tay bên dưới.</p>
        )}

        <label htmlFor="lookup">{activeTab.label}</label>
        {tab === "serial" ? (
          <input
            id="lookup"
            name="serial"
            value={serial}
            onChange={(event) => setSerial(event.target.value)}
            placeholder="Ví dụ: 5CD1234ABC"
            autoCapitalize="characters"
            autoComplete="off"
            spellCheck={false}
          />
        ) : (
          <input
            id="lookup"
            name="phone"
            value={phone}
            onChange={(event) => setPhone(event.target.value)}
            placeholder="Ví dụ: 0984496260"
            inputMode="tel"
            autoComplete="tel"
          />
        )}
        <p className="hint">{activeTab.hint}</p>

        <button className="primary" type="submit" disabled={loading}>
          {loading ? "Đang tra cứu…" : "Tra cứu bảo hành"}
        </button>

        <div aria-live="polite">
          {error && <p className="alert alert-error">{error}</p>}
          {items && items.length === 0 && (
            <div className="alert alert-empty">
              <strong>Không tìm thấy thông tin bảo hành.</strong>
              <p>Kiểm tra lại serial hoặc số điện thoại. Nếu vẫn không thấy, gọi hotline {HOTLINE}.</p>
            </div>
          )}
          {items && items.length > 0 && (
            <div className="results">
              {items.map((item, index) => (
                <ResultCard key={`${item.serial}-${index}`} item={item} />
              ))}
            </div>
          )}
        </div>
      </form>

      <section className="card support">
        <h2>Cần hỗ trợ thêm?</h2>
        <p>Gửi serial và tình trạng máy qua Zalo OA để cửa hàng kiểm tra, hoặc gọi trực tiếp trong giờ mở cửa 08:00–20:00.</p>
        <div className="support-actions">
          {OA_ID ? (
            <button className="secondary" type="button" onClick={openSupport}>
              <ChatIcon /> Nhắn Zalo OA
            </button>
          ) : null}
          <a className="secondary" href={`tel:${HOTLINE.replace(/\./g, "")}`}>
            Gọi {HOTLINE}
          </a>
        </div>
      </section>

      <footer className="foot">
        <p>Số điện thoại được lưu để OSCAR hỗ trợ bảo hành và chăm sóc khách hàng.</p>
        <a href={POLICY_URL}>Chính sách bảo hành</a>
        <p>Kết quả dựa trên dữ liệu bán hàng tại cửa hàng. Chỉ hiển thị tên máy và hạn bảo hành.</p>
      </footer>
    </main>
  );
}
