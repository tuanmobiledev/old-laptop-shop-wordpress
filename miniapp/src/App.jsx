import { useState } from "react";
import { getAccessToken, getPhoneNumber, getUserInfo, openChat, openPhone } from "zmp-sdk";
import oscarLogo from "./assets/oscar-logo.webp";
import { daysLeft, formatDate, normalizePhone } from "./format.js";
import { exchangePhone } from "./zalo.js";

const API_BASE = (import.meta.env.VITE_API_BASE || "https://maytinhthuduc.com").replace(/\/$/, "");
const OA_ID = import.meta.env.VITE_ZALO_OA_ID || "";
const HOTLINE_SALES = "0984.496.260";
const HOTLINE_TECH = "0523.755.755";
const EMAIL = "maytinhoscar@gmail.com";

const PHONE_HINT = "Số điện thoại đã dùng khi mua tại cửa hàng.";
const ZALO_PURPOSE =
  "OSCAR dùng số điện thoại và tên Zalo của bạn để tra cứu bảo hành máy đã mua và hỗ trợ chăm sóc khách hàng.";

function callPhone(number) {
  const phoneNumber = String(number).replace(/[^\d+]/g, "");
  const fallback = () => {
    window.location.href = `tel:${phoneNumber}`;
  };
  if (typeof window !== "undefined" && window.ZaloJavaScriptInterface) {
    try {
      Promise.resolve(openPhone({ phoneNumber })).catch(fallback);
      return;
    } catch {
      // Fallback to tel: outside Zalo.
    }
  }
  fallback();
}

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

function warrantyProgress(item) {
  if (!item.boughtAt || !item.warrantyUntil) return null;
  const start = Date.parse(item.boughtAt);
  const end = Date.parse(item.warrantyUntil);
  if (!Number.isFinite(start) || !Number.isFinite(end) || end <= start) return null;
  const total = end - start;
  const left = Math.max(0, end - Date.now());
  return Math.max(0, Math.min(100, Math.round((left / total) * 100)));
}

function formatPhone(phone) {
  const digits = String(phone || "");
  return /^\d{10}$/.test(digits) ? `${digits.slice(0, 4)} ${digits.slice(4, 7)} ${digits.slice(7)}` : digits;
}

function ShieldIcon() {
  return (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
      <path d="M12 3 5 6v6c0 4.4 3 8 7 9 4-1 7-4.6 7-9V6l-7-3Z" strokeLinejoin="round" />
      <path d="m9 12 2 2 4-4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function PhoneIcon() {
  return (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.9" aria-hidden="true">
      <path d="M6.6 3h3l1.4 4-2 1.4a12 12 0 0 0 5.6 5.6l1.4-2 4 1.4v3a2 2 0 0 1-2.2 2A16 16 0 0 1 4.6 5.2 2 2 0 0 1 6.6 3Z" strokeLinejoin="round" />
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

function PhoneOffIcon() {
  return (
    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
      <path d="M6.6 3h3l1.4 4-2 1.4a12 12 0 0 0 5.6 5.6l1.4-2 4 1.4v3a2 2 0 0 1-2.2 2A16 16 0 0 1 4.6 5.2 2 2 0 0 1 6.6 3Z" strokeLinejoin="round" />
      <path d="m4 4 16 16" strokeLinecap="round" />
    </svg>
  );
}

function SearchIcon() {
  return (
    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
      <circle cx="11" cy="11" r="7" />
      <path d="m20 20-4-4" strokeLinecap="round" />
    </svg>
  );
}

function AlertShieldIcon() {
  return (
    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
      <path d="M12 3 5 6v6c0 4.4 3 8 7 9 4-1 7-4.6 7-9V6l-7-3Z" strokeLinejoin="round" />
      <path d="M12 8v5M12 16.5v.01" strokeLinecap="round" />
    </svg>
  );
}

function ResultCard({ item }) {
  const days = daysLeft(item.warrantyUntil);
  const status = item.warrantyUntil ? (item.active ? "active" : "expired") : "unknown";
  const statusLabel = { active: "Còn bảo hành", expired: "Hết bảo hành", unknown: "Chưa có hạn bảo hành" }[status];
  const progress = warrantyProgress(item);
  const low = status === "active" && days !== null && days <= 30;

  return (
    <article className="result">
      <header className="result-head">
        <p className="result-label">Sản phẩm</p>
        <span className={`pill pill-${status}`}>{statusLabel}</span>
      </header>
      <h3>{item.product || "Laptop OSCAR"}</h3>

      {progress !== null && (
        <div className="warranty-meter" aria-hidden="true">
          <span className={`warranty-meter-fill is-${status}${low ? " is-low" : ""}`} style={{ width: `${progress}%` }} />
        </div>
      )}

      <dl className="result-grid">
        <div>
          <dt>Serial</dt>
          <dd className="serial-value">{item.serial || "—"}</dd>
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
        <p className={`result-note ${low ? "is-warning" : ""}`}>
          {low ? `Sắp hết hạn — còn ${days} ngày.` : `Còn ${days} ngày bảo hành.`}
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
  const [phone, setPhone] = useState("");
  const [loading, setLoading] = useState(false);
  const [items, setItems] = useState(null);
  const [error, setError] = useState("");
  const [searched, setSearched] = useState("");
  const [zaloStatus, setZaloStatus] = useState("idle");
  const [zaloMeta, setZaloMeta] = useState(null);
  const [showPolicy, setShowPolicy] = useState(false);
  const [notFound, setNotFound] = useState(null);
  const [showZaloError, setShowZaloError] = useState(false);
  const [manualOpen, setManualOpen] = useState(false);
  const [manualFailed, setManualFailed] = useState(false);

  const inZalo = typeof window !== "undefined" && Boolean(window.ZaloJavaScriptInterface);
  const showManual = manualOpen || !inZalo;
  const hasResults = Boolean(items && items.length > 0);

  async function useZaloPhone() {
    if (loading || zaloStatus === "trying") return;
    setError("");
    setItems(null);
    setNotFound(null);
    setZaloStatus("trying");

    try {
      const { token } = await getPhoneNumber();
      const accessToken = String(await getAccessToken());
      const value = await exchangePhone({ code: token, accessToken, apiBase: API_BASE });

      let id = "";
      let name = "";
      try {
        const info = await getUserInfo({ autoRequestPermission: true });
        id = info?.userInfo?.id || "";
        name = info?.userInfo?.name || "";
      } catch {
        // Tên Zalo là tuỳ chọn.
      }

      setPhone(value);
      setZaloMeta({ phone: value, id, name });
      setZaloStatus("done");
      setManualOpen(false);
      setSearched(value);
      setLoading(true);
      const result = await lookup({ phone: value, source: "zalo", zalo_user_id: id, display_name: name });
      setLoading(false);
      if (result.error) setError(result.error);
      else {
        setItems(result.items);
        if (result.items.length === 0) setNotFound({ phone: value, source: "zalo" });
      }
    } catch {
      setZaloStatus("failed");
      setShowZaloError(true);
    }
  }

  async function onSubmit(event) {
    event.preventDefault();
    if (loading) return;
    setError("");
    setItems(null);
    setNotFound(null);

    const params = {};
    const value = normalizePhone(phone);
    if (!/^0\d{9}$/.test(value)) {
      setError("Nhập số điện thoại 10 số, ví dụ 0984496260.");
      return;
    }
    params.phone = value;
    const source = zaloMeta && zaloMeta.phone === value ? "zalo" : "manual";
    params.source = source;
    if (zaloMeta && zaloMeta.phone === value) {
      params.zalo_user_id = zaloMeta.id;
      params.display_name = zaloMeta.name;
    }
    setSearched(value);

    setLoading(true);
    const result = await lookup(params);
    setLoading(false);

    if (result.error) {
      setError(result.error);
      return;
    }
    setItems(result.items);
    if (result.items.length === 0) {
      if (source === "manual") setManualFailed(true);
      setNotFound({ phone: value, source });
    }
  }

  function handleAnotherNumber() {
    const source = notFound?.source;
    setNotFound(null);
    setItems(null);
    setError("");
    setPhone("");
    if (source === "zalo") setManualOpen(true);
  }

  function openSupport() {
    const message = searched ? `Tôi cần hỗ trợ bảo hành cho số điện thoại ${searched}.` : "Tôi cần hỗ trợ bảo hành.";
    if (!OA_ID) return;
    try {
      Promise.resolve(openChat({ type: "oa", id: OA_ID, message })).catch(() => {});
    } catch {
      // openChat only works inside Zalo.
    }
  }

  return (
    <main className="app">
      <header className="topbar">
        <img className="brand-logo" src={oscarLogo} alt="OSCAR - Laptop Thủ Đức" />
        <div className="brand-text">
          <span className="brand-name">Laptop OSCAR</span>
          <span className="brand-sub">Thủ Đức · Tra cứu bảo hành</span>
        </div>
      </header>

      <section className="hero">
        {hasResults ? (
          <>
            <span className="eyebrow">
              <ShieldIcon /> Bảo hành chính hãng
            </span>
            <h1>Kết quả tra cứu</h1>
            <p>Máy đã mua tại Laptop OSCAR Thủ Đức.</p>
          </>
        ) : showManual ? (
          <>
            <span className="eyebrow">Tra cứu thủ công</span>
            <h1>Nhập số điện thoại đã mua</h1>
            <p>Dùng số điện thoại bạn đã cung cấp khi mua máy tại OSCAR.</p>
          </>
        ) : (
          <>
            <span className="eyebrow">
              <ShieldIcon /> Bảo hành chính hãng
            </span>
            <h1>Kiểm tra bảo hành máy đã mua</h1>
            <p>Tra cứu bằng số điện thoại Zalo đã dùng khi mua. Không cần giữ tem giấy.</p>
          </>
        )}
      </section>

      <form className="card form" onSubmit={onSubmit}>
        {!hasResults && inZalo && !showManual && (
          <div className="zalo-block">
            <p className="purpose">{ZALO_PURPOSE}</p>
            <button
              className="primary cta"
              type="button"
              onClick={useZaloPhone}
              disabled={loading || zaloStatus === "trying"}
            >
              <PhoneIcon />
              {zaloStatus === "trying" ? "Đang lấy số từ Zalo…" : "Dùng số điện thoại Zalo"}
            </button>
            <p className="privacy-note">Chỉ dùng để tra cứu bảo hành và chăm sóc khách hàng.</p>
          </div>
        )}

        {!hasResults && showManual && (
          <>
            <label htmlFor="lookup">Số điện thoại</label>
            <input
              id="lookup"
              name="phone"
              value={phone}
              onChange={(event) => setPhone(event.target.value)}
              placeholder="Ví dụ: 0984496260"
              inputMode="tel"
              autoComplete="tel"
            />
            <p className="hint">{PHONE_HINT}</p>

            <button className="primary" type="submit" disabled={loading}>
              {loading ? "Đang tra cứu…" : "Tra cứu bảo hành"}
            </button>

            {inZalo && !zaloMeta && !manualFailed && (
              <>
                <div className="divider">
                  <span>hoặc</span>
                </div>
                <button
                  className="secondary full"
                  type="button"
                  onClick={useZaloPhone}
                  disabled={loading || zaloStatus === "trying"}
                >
                  <PhoneIcon />
                  {zaloStatus === "trying" ? "Đang lấy số từ Zalo…" : "Dùng số điện thoại Zalo"}
                </button>
              </>
            )}
          </>
        )}

        <div aria-live="polite">
          {error && <p className="alert alert-error">{error}</p>}
          {hasResults && (
            <div className="results">
              <p className="results-title">Kết quả tra cứu · {items.length} máy</p>
              {items.map((item, index) => (
                <ResultCard key={`${item.serial}-${index}`} item={item} />
              ))}
            </div>
          )}
        </div>
      </form>

      <section className="card support">
        <h2>Cần hỗ trợ thêm?</h2>
        <p>Gửi serial và tình trạng máy qua Zalo OA, hoặc gọi trực tiếp trong giờ mở cửa 08:00–20:00.</p>
        <div className="support-actions">
          {OA_ID ? (
            <button className="support-zalo" type="button" onClick={openSupport}>
              <ChatIcon /> Nhắn Zalo OA
            </button>
          ) : null}
          <div className="support-contacts">
            <a
              className="support-contact"
              href="tel:0984496260"
              onClick={(event) => {
                event.preventDefault();
                callPhone(HOTLINE_SALES);
              }}
            >
              <span>Bán hàng</span>
              <strong>{HOTLINE_SALES}</strong>
            </a>
            <a
              className="support-contact"
              href="tel:0523755755"
              onClick={(event) => {
                event.preventDefault();
                callPhone(HOTLINE_TECH);
              }}
            >
              <span>Kỹ thuật</span>
              <strong>{HOTLINE_TECH}</strong>
            </a>
          </div>
        </div>
      </section>

      <footer className="foot">
        <p>Số điện thoại và tên Zalo được lưu để OSCAR hỗ trợ bảo hành và chăm sóc khách hàng.</p>
        <button className="link-btn" type="button" onClick={() => setShowPolicy((open) => !open)}>
          {showPolicy ? "Ẩn chính sách dữ liệu" : "Chính sách dữ liệu"}
        </button>
        {showPolicy && (
          <div className="policy-box">
            <strong>Chính sách dữ liệu của Tra cứu bảo hành Laptop Oscar (OSCAR - maytinhthuduc.com)</strong>
            <p>
              Khi bạn đồng ý chia sẻ số điện thoại và tên Zalo, OSCAR lưu các thông tin này để tra cứu bảo hành,
              liên hệ hỗ trợ và chăm sóc khách hàng, tối đa 24 tháng. Không dùng cho mục đích khác, không chia sẻ
              cho bên thứ ba. Bạn có thể yêu cầu xoá qua hotline {HOTLINE_SALES}, {HOTLINE_TECH} hoặc email {EMAIL}.
            </p>
          </div>
        )}
        <p>Kết quả dựa trên dữ liệu bán hàng tại cửa hàng. Chỉ hiển thị tên máy và hạn bảo hành.</p>
      </footer>

      {notFound && !showZaloError && (
        <div className="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="not-found-title">
          <div className="modal">
            <button
              className="modal-close"
              type="button"
              aria-label="Đóng"
              onClick={() => setNotFound(null)}
            >
              ×
            </button>
            <div className={`modal-icon ${notFound.source === "zalo" ? "search" : "warn"}`} aria-hidden="true">
              {notFound.source === "zalo" ? <SearchIcon /> : <AlertShieldIcon />}
            </div>
            <h2 id="not-found-title">
              {notFound.source === "zalo" ? "Không tìm thấy máy với số Zalo này" : "Không tìm thấy thông tin bảo hành"}
            </h2>
            {notFound.source === "zalo" ? (
              <p>
                Số <strong>{formatPhone(notFound.phone)}</strong> chưa có trong dữ liệu bảo hành. Có thể bạn đã mua bằng
                số điện thoại khác.
              </p>
            ) : (
              <p>
                Số <strong>{formatPhone(notFound.phone)}</strong> chưa có trong dữ liệu bảo hành. Kiểm tra lại số đã dùng
                khi mua máy, hoặc liên hệ OSCAR để được hỗ trợ.
              </p>
            )}
            <div className="modal-contacts">
              <a
                className="contact-row"
                href="tel:0984496260"
                onClick={(event) => {
                  event.preventDefault();
                  callPhone(HOTLINE_SALES);
                }}
              >
                <span>Bán hàng</span>
                {HOTLINE_SALES}
              </a>
              <a
                className="contact-row"
                href="tel:0523755755"
                onClick={(event) => {
                  event.preventDefault();
                  callPhone(HOTLINE_TECH);
                }}
              >
                <span>Kỹ thuật</span>
                {HOTLINE_TECH}
              </a>
            </div>
            <div className="modal-actions">
              <a
                className="secondary"
                href="tel:0984496260"
                onClick={(event) => {
                  event.preventDefault();
                  callPhone(HOTLINE_SALES);
                }}
              >
                Gọi bán hàng
              </a>
              <button className="primary" type="button" onClick={handleAnotherNumber}>
                Nhập số khác
              </button>
            </div>
          </div>
        </div>
      )}

      {showZaloError && (
        <div className="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="zalo-error-title">
          <div className="modal">
            <button
              className="modal-close"
              type="button"
              aria-label="Đóng"
              onClick={() => setShowZaloError(false)}
            >
              ×
            </button>
            <div className="modal-icon warn" aria-hidden="true">
              <PhoneOffIcon />
            </div>
            <h2 id="zalo-error-title">Không lấy được số từ Zalo</h2>
            <p>
              Bạn chưa cấp quyền truy cập số điện thoại hoặc Zalo chưa trả về số. Nhập số đã dùng khi mua để tra cứu bảo
              hành.
            </p>
            <div className="modal-actions">
              <button
                className="secondary"
                type="button"
                onClick={() => {
                  setShowZaloError(false);
                  useZaloPhone();
                }}
              >
                Thử lại
              </button>
              <button
                className="primary"
                type="button"
                onClick={() => {
                  setShowZaloError(false);
                  setManualOpen(true);
                }}
              >
                Nhập số điện thoại
              </button>
            </div>
          </div>
        </div>
      )}
    </main>
  );
}
