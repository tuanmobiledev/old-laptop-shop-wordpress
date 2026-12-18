import { useState } from "react";
import { getAccessToken, getPhoneNumber, getUserInfo, nativeStorage, openChat, openPhone } from "zmp-sdk";
import oscarLogo from "./assets/oscar-logo.webp";
import { daysLeft, formatDate, normalizePhone } from "./format.js";
import { DEFAULT_LANG, LANGUAGES, TEXT } from "./i18n.js";
import { exchangePhone } from "./zalo.js";

const API_BASE = (import.meta.env.VITE_API_BASE || "https://maytinhthuduc.com").replace(/\/$/, "");
const OA_ID = import.meta.env.VITE_ZALO_OA_ID || "";
const HOTLINE_SALES = "0984.496.260";
const HOTLINE_TECH = "0523.755.755";
const EMAIL = "maytinhoscar@gmail.com";
const LANG_KEY = "oscar_miniapp_lang";

function loadLang() {
  try {
    const value = nativeStorage.getItem(LANG_KEY);
    if (value && TEXT[value]) return value;
  } catch {
    // Fallback to localStorage outside Zalo.
  }
  try {
    const value = window.localStorage.getItem(LANG_KEY);
    if (value && TEXT[value]) return value;
  } catch {
    // Storage unavailable.
  }
  return DEFAULT_LANG;
}

function saveLang(code) {
  try {
    nativeStorage.setItem(LANG_KEY, code);
  } catch {
    // Ignore native storage errors.
  }
  try {
    window.localStorage.setItem(LANG_KEY, code);
  } catch {
    // Ignore localStorage errors.
  }
}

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

async function lookup(params, t) {
  const query = new URLSearchParams(params).toString();
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 15000);
  try {
    const res = await fetch(`${API_BASE}/wp-json/oscar/v1/warranty?${query}`, {
      signal: controller.signal,
      headers: { Accept: "application/json" },
    });
    const data = await res.json().catch(() => ({}));
    if (res.status === 429) return { error: t.errRate };
    if (!res.ok) return { error: t.errServer };
    return { items: Array.isArray(data.items) ? data.items : [] };
  } catch {
    return { error: t.errNetwork };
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

function GlobeIcon() {
  return (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
      <circle cx="12" cy="12" r="9" />
      <path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18" />
    </svg>
  );
}

function ChevronIcon() {
  return (
    <svg className="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
      <path d="m6 9 6 6 6-6" />
    </svg>
  );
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

function ResultCard({ item, t }) {
  const days = daysLeft(item.warrantyUntil);
  const status = item.warrantyUntil ? (item.active ? "active" : "expired") : "unknown";
  const statusLabel = { active: t.statusActive, expired: t.statusExpired, unknown: t.statusUnknown }[status];
  const progress = warrantyProgress(item);
  const low = status === "active" && days !== null && days <= 30;

  return (
    <article className="result">
      <header className="result-head">
        <p className="result-label">{t.productLabel}</p>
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
          <dt>{t.serialLabel}</dt>
          <dd className="serial-value">{item.serial || "—"}</dd>
        </div>
        <div>
          <dt>{t.boughtAtLabel}</dt>
          <dd>{formatDate(item.boughtAt) || "—"}</dd>
        </div>
        <div>
          <dt>{t.termLabel}</dt>
          <dd>{item.months ? t.monthsValue(item.months) : "—"}</dd>
        </div>
        <div>
          <dt>{t.expiresLabel}</dt>
          <dd>{formatDate(item.warrantyUntil) || "—"}</dd>
        </div>
      </dl>

      {status === "active" && days !== null && (
        <p className={`result-note ${low ? "is-warning" : ""}`}>{low ? t.noteLow(days) : t.noteActive(days)}</p>
      )}
      {status === "expired" && days !== null && (
        <p className="result-note">{t.noteExpired(Math.abs(days))}</p>
      )}
      {status === "unknown" && <p className="result-note">{t.noteUnknown}</p>}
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
  const [lang, setLang] = useState(loadLang);
  const [langMenuOpen, setLangMenuOpen] = useState(false);

  const t = TEXT[lang] || TEXT[DEFAULT_LANG];
  const activeLang = LANGUAGES.find((item) => item.code === lang) || LANGUAGES[0];
  const inZalo = typeof window !== "undefined" && Boolean(window.ZaloJavaScriptInterface);
  const showManual = manualOpen || !inZalo;
  const hasResults = Boolean(items && items.length > 0);

  function changeLang(code) {
    setLang(code);
    saveLang(code);
    setLangMenuOpen(false);
  }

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
      const result = await lookup({ phone: value, source: "zalo", zalo_user_id: id, display_name: name }, t);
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
      setError(t.errInvalidPhone);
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
    const result = await lookup(params, t);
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
    const message = t.supportMessage(searched);
    if (!OA_ID) return;
    try {
      Promise.resolve(openChat({ type: "oa", id: OA_ID, message })).catch(() => {});
    } catch {
      // openChat only works inside Zalo.
    }
  }

  return (
    <main className="app">
      {langMenuOpen && (
        <button
          className="lang-backdrop"
          type="button"
          aria-label={t.close}
          onClick={() => setLangMenuOpen(false)}
        />
      )}
      <header className="topbar">
        <img className="brand-logo" src={oscarLogo} alt="OSCAR - Laptop Thủ Đức" />
        <div className="brand-text">
          <span className="brand-name">Laptop OSCAR</span>
          <span className="brand-sub">{t.brandSub}</span>
        </div>
        <div className="lang-wrap">
          <button
            className="lang-btn"
            type="button"
            aria-label={t.languageLabel}
            aria-haspopup="listbox"
            aria-expanded={langMenuOpen}
            onClick={() => setLangMenuOpen((open) => !open)}
          >
            <GlobeIcon />
            {activeLang.short}
            <ChevronIcon />
          </button>
          {langMenuOpen && (
            <div className="lang-menu" role="listbox" aria-label={t.languageLabel}>
              {LANGUAGES.map((item) => (
                <button
                  key={item.code}
                  className={`lang-option${item.code === lang ? " active" : ""}`}
                  type="button"
                  role="option"
                  aria-selected={item.code === lang}
                  onClick={() => changeLang(item.code)}
                >
                  {item.label}
                  {item.code === lang ? <span className="check">✓</span> : null}
                </button>
              ))}
            </div>
          )}
        </div>
      </header>

      <section className="hero">
        {hasResults ? (
          <>
            <span className="eyebrow">
              <ShieldIcon /> {t.heroWarranty}
            </span>
            <h1>{t.heroResultTitle}</h1>
            <p>{t.heroResultDesc}</p>
          </>
        ) : showManual ? (
          <>
            <span className="eyebrow">{t.heroManualEyebrow}</span>
            <h1>{t.heroManualTitle}</h1>
            <p>{t.heroManualDesc}</p>
          </>
        ) : (
          <>
            <span className="eyebrow">
              <ShieldIcon /> {t.heroWarranty}
            </span>
            <h1>{t.heroTitle}</h1>
            <p>{t.heroDesc}</p>
          </>
        )}
      </section>

      <form className="card form" onSubmit={onSubmit}>
        {!hasResults && inZalo && !showManual && (
          <div className="zalo-block">
            <p className="purpose">{t.purpose}</p>
            <button
              className="primary cta"
              type="button"
              onClick={useZaloPhone}
              disabled={loading || zaloStatus === "trying"}
            >
              <PhoneIcon />
              {zaloStatus === "trying" ? t.zaloTrying : t.useZalo}
            </button>
            <p className="privacy-note">{t.privacyNote}</p>
          </div>
        )}

        {!hasResults && showManual && (
          <>
            <label htmlFor="lookup">{t.phoneLabel}</label>
            <input
              id="lookup"
              name="phone"
              value={phone}
              onChange={(event) => setPhone(event.target.value)}
              placeholder={t.phonePlaceholder}
              inputMode="tel"
              autoComplete="tel"
            />
            <p className="hint">{t.phoneHint}</p>

            <button className="primary" type="submit" disabled={loading}>
              {loading ? t.searching : t.search}
            </button>

            {inZalo && !zaloMeta && !manualFailed && (
              <>
                <div className="divider">
                  <span>{t.or}</span>
                </div>
                <button
                  className="secondary full"
                  type="button"
                  onClick={useZaloPhone}
                  disabled={loading || zaloStatus === "trying"}
                >
                  <PhoneIcon />
                  {zaloStatus === "trying" ? t.zaloTrying : t.useZalo}
                </button>
              </>
            )}
          </>
        )}

        <div aria-live="polite">
          {error && <p className="alert alert-error">{error}</p>}
          {hasResults && (
            <div className="results">
              <p className="results-title">{t.resultsTitle(items.length)}</p>
              {items.map((item, index) => (
                <ResultCard key={`${item.serial}-${index}`} item={item} t={t} />
              ))}
            </div>
          )}
        </div>
      </form>

      <section className="card support">
        <h2>{t.supportTitle}</h2>
        <p>{t.supportDesc}</p>
        <div className="support-actions">
          {OA_ID ? (
            <button className="support-zalo" type="button" onClick={openSupport}>
              <ChatIcon /> {t.chatZalo}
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
              <span>{t.sales}</span>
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
              <span>{t.technical}</span>
              <strong>{HOTLINE_TECH}</strong>
            </a>
          </div>
        </div>
      </section>

      <footer className="foot">
        <p>{t.footerLog}</p>
        <button className="link-btn" type="button" onClick={() => setShowPolicy((open) => !open)}>
          {showPolicy ? t.policyHide : t.policyShow}
        </button>
        {showPolicy && (
          <div className="policy-box">
            <strong>{t.policyTitle}</strong>
            <p>{t.policyBody({ sales: HOTLINE_SALES, tech: HOTLINE_TECH, email: EMAIL })}</p>
          </div>
        )}
        <p>{t.footerNote}</p>
      </footer>

      {notFound && !showZaloError && (
        <div className="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="not-found-title">
          <div className="modal">
            <button
              className="modal-close"
              type="button"
              aria-label={t.close}
              onClick={() => setNotFound(null)}
            >
              ×
            </button>
            <div className={`modal-icon ${notFound.source === "zalo" ? "search" : "warn"}`} aria-hidden="true">
              {notFound.source === "zalo" ? <SearchIcon /> : <AlertShieldIcon />}
            </div>
            <h2 id="not-found-title">
              {notFound.source === "zalo" ? t.notFoundZaloTitle : t.notFoundManualTitle}
            </h2>
            <p>
              {notFound.source === "zalo" ? t.notFoundZaloPrefix : t.notFoundManualPrefix}{" "}
              <strong>{formatPhone(notFound.phone)}</strong>{" "}
              {notFound.source === "zalo" ? t.notFoundZaloSuffix : t.notFoundManualSuffix}
            </p>
            <div className="modal-contacts">
              <a
                className="contact-row"
                href="tel:0984496260"
                onClick={(event) => {
                  event.preventDefault();
                  callPhone(HOTLINE_SALES);
                }}
              >
                <span>{t.sales}</span>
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
                <span>{t.technical}</span>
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
                {t.callSales}
              </a>
              <button className="primary" type="button" onClick={handleAnotherNumber}>
                {t.anotherNumber}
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
              aria-label={t.close}
              onClick={() => setShowZaloError(false)}
            >
              ×
            </button>
            <div className="modal-icon warn" aria-hidden="true">
              <PhoneOffIcon />
            </div>
            <h2 id="zalo-error-title">{t.zaloErrorTitle}</h2>
            <p>{t.zaloErrorBody}</p>
            <div className="modal-actions">
              <button
                className="secondary"
                type="button"
                onClick={() => {
                  setShowZaloError(false);
                  useZaloPhone();
                }}
              >
                {t.retry}
              </button>
              <button
                className="primary"
                type="button"
                onClick={() => {
                  setShowZaloError(false);
                  setManualOpen(true);
                }}
              >
                {t.enterPhone}
              </button>
            </div>
          </div>
        </div>
      )}
    </main>
  );
}
