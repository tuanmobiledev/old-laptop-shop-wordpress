#!/usr/bin/env node
/**
 * Thay WF04 (n8n đã bị xoá 04/11): mỗi ngày sinh 1 bài blog, đăng lên
 * maytinhthuduc.com qua /wp-json/oscar/v1/blog/create, rồi đăng link lên
 * Facebook Page.
 *
 * Env bắt buộc (nạp từ Passbolt bằng `passbolt exec`, không ghi ra file):
 *   OSCAR_BLOG_API_TOKEN  khớp env OSCAR_BLOG_API_TOKEN của container WP
 *   ANTHROPIC_API_KEY     tuỳ chọn; thiếu thì gọi `claude -p` (CLI đã đăng nhập)
 * Env tuỳ chọn:
 *   FB_PAGE_ID, FB_PAGE_TOKEN   thiếu thì bỏ qua bước Facebook
 *   OSCAR_SITE                  mặc định https://maytinhthuduc.com
 *   OSCAR_LLM_MODEL             mặc định claude-sonnet-5-5
 *   OSCAR_STATE_DIR             mặc định /var/lib/oscar-blog
 *
 * Chạy tay: OSCAR_BLOG_API_TOKEN=... ANTHROPIC_API_KEY=... node blog-daily.mjs --dry-run
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

const SITE = process.env.OSCAR_SITE || 'https://maytinhthuduc.com';
const MODEL = process.env.OSCAR_LLM_MODEL || 'claude-sonnet-5-5';
const STATE_DIR = process.env.OSCAR_STATE_DIR || '/var/lib/oscar-blog';
const DRY_RUN = process.argv.includes('--dry-run');

const CATEGORIES = [
  'danh-gia-san-pham',
  'tu-van-chon-mua',
  'kien-thuc-laptop',
  'su-dung-bao-duong',
  'so-sanh',
  'tin-cong-nghe',
];

const SHOP = {
  name: 'Laptop OSCAR Thủ Đức',
  address: '33A Đường số 17, Phường Thủ Đức, TP.HCM',
  hotline: '0984 496 260',
};

const fail = (msg) => {
  console.error(`[blog-daily] FAIL: ${msg}`);
  process.exit(1);
};

const requireEnv = (name) => {
  const value = process.env[name];
  if (!value) fail(`thiếu env ${name}`);
  return value;
};

const readState = () => {
  const file = path.join(STATE_DIR, 'state.json');
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch {
    return { history: [] };
  }
};

const writeState = (state) => {
  fs.mkdirSync(STATE_DIR, { recursive: true });
  state.history = state.history.slice(-60);
  fs.writeFileSync(path.join(STATE_DIR, 'state.json'), JSON.stringify(state, null, 2));
};

// Xoay vòng category theo lịch sử để không lặp 2 ngày liền và đủ 6 nhóm.
const pickCategory = (history) => {
  const last = history.at(-1)?.category;
  const used = new Set(history.slice(-6).map((item) => item.category));
  const fresh = CATEGORIES.filter((cat) => cat !== last && !used.has(cat));
  const pool = fresh.length ? fresh : CATEGORIES.filter((cat) => cat !== last);
  return pool[Math.floor(Math.random() * pool.length)];
};

const fetchProducts = async () => {
  try {
    const res = await fetch(`${SITE}/wp-json/oscar/v1/products`, { headers: { accept: 'application/json' } });
    if (!res.ok) return [];
    const list = await res.json();
    return Array.isArray(list) ? list : [];
  } catch {
    return [];
  }
};

const productBrief = (product) => ({
  name: product.name,
  price: product.price,
  brand: product.brand,
  cpu: product.cpu,
  gpu: product.gpu,
  ram: product.ram,
  ssd: product.ssd,
  screen: product.screen,
  batteryWh: product.batteryWh,
  condition: product.condition,
  stock: product.stock,
});

const buildPrompt = (category, products, history) => {
  const previous = history.slice(-20).map((item) => `- ${item.title}`).join('\n') || '(chưa có)';
  const shopFacts = `${SHOP.name}, ${SHOP.address}, hotline ${SHOP.hotline}. Máy cũ like new, bảo hành 6-12 tháng, đổi trả 7 ngày, trả góp 0%.`;

  let grounding = '';
  if (['danh-gia-san-pham', 'so-sanh'].includes(category) && products.length) {
    const sample = products.map(productBrief);
    grounding = `Dữ liệu sản phẩm thật đang bán (chỉ được dùng số liệu trong đây, không bịa thêm):\n${JSON.stringify(sample, null, 1)}`;
  } else {
    grounding = 'Không có dữ liệu sản phẩm kèm theo. Không nêu giá cụ thể, không bịa model hay thông số.';
  }

  return `Viết 1 bài blog tiếng Việt cho ${SHOP.name}.
Chủ đề: ${category}.
Thông tin cửa hàng (dùng đúng, không đổi): ${shopFacts}
${grounding}

Yêu cầu:
- 700-1100 từ, giọng tư vấn thực tế, câu ngắn, không sáo rỗng, không emoji.
- Mở bài 2-3 câu nêu vấn đề người mua gặp.
- 3-4 mục H2 có nội dung cụ thể; được dùng ul/li, strong, table nếu hợp.
- 1 mục "Câu hỏi thường gặp" với 2-3 cặp H3 + trả lời ngắn.
- Kết bài mời xem máy tại cửa hàng, chèn đúng địa chỉ và hotline ở trên.
- Không bịa benchmark, không cam kết bảo hành ngoài "6-12 tháng", "đổi trả 7 ngày".
- Tiêu đề 50-65 ký tự, tự nhiên, không viết hoa toàn bộ.
- Tránh trùng các bài đã đăng:
${previous}

Trả về DUY NHẤT JSON hợp lệ, không markdown fence:
{"title":"...","excerpt":"...","content_html":"<p>...</p>","category_slug":"${category}"}`;
};

// Không có ANTHROPIC_API_KEY thì dùng Claude Code CLI đã đăng nhập sẵn (headless).
// --strict-mcp-config để bỏ schema MCP: mỗi lần gọi bớt ~5k token input.
// Model hay nối thêm lời giải thích sau JSON; cắt đúng khối {...} ngoài cùng.
const extractJson = (text) => {
  const clean = text.replace(/^```(?:json)?\s*/i, '').replace(/```\s*$/, '').trim();
  const start = clean.indexOf('{');
  const end = clean.lastIndexOf('}');
  return start >= 0 && end > start ? clean.slice(start, end + 1) : clean;
};

const callCli = (prompt) => {
  const bin = process.env.OSCAR_LLM_CLI || 'claude';
  // Prompt qua stdin: argv dài + ký tự tiếng Việt làm CLI exit 1 dưới systemd.
  const args = ['-p', '--strict-mcp-config', '--max-turns', '2', '--output-format', 'json'];
  // spawnSync thay execFileSync: CLI có thể exit 1 dù vẫn in JSON kết quả ra stdout.
  const run = () => spawnSync(bin, args, { input: prompt, encoding: 'utf8', timeout: 420000, maxBuffer: 32 * 1024 * 1024, cwd: '/tmp' });
  let res = run();
  const noJson = !res.stdout || !res.stdout.includes('{"duration_api_ms"') && !res.stdout.includes('"is_error"');
  if (noJson) {
    console.error(`[blog-daily] CLI lỗi (status ${res.status}), thử lại: ${String(res.stderr || '').slice(-300)}`);
    res = run();
  }
  const out = res.stdout || '';
  if (!out.trim()) {
    fs.writeFileSync(path.join(STATE_DIR, 'last-cli-error.txt'), String(res.stderr || ''));
    fail(`CLI không trả gì (status ${res.status}); stderr: ${String(res.stderr || '').slice(-300)}`);
  }
  const last = out.trim().split('\n').filter((line) => line.startsWith('{')).pop();
  if (!last) fail(`CLI không trả JSON: ${out.slice(0, 300)}`);
  const data = JSON.parse(last);
  if (data.is_error) {
    const meta = { subtype: data.subtype, api_error_status: data.api_error_status, terminal: data.terminal_reason, turns: data.num_turns, result: String(data.result || '').slice(0, 200) };
    fs.writeFileSync(path.join(STATE_DIR, 'last-cli-error.json'), JSON.stringify({ meta, stderr: String(res.stderr || '').slice(-800) }, null, 1));
    fail(`CLI lỗi: ${JSON.stringify(meta)}`);
  }
  const text = data.result || '';
  const jsonText = extractJson(text);
  try {
    return JSON.parse(jsonText);
  } catch (error) {
    fs.writeFileSync(path.join(STATE_DIR, 'last-cli-output.txt'), text);
    fail(`model không trả JSON hợp lệ (${error.message}); đầu: ${text.slice(0, 160)}; cuối: ${text.slice(-160)}`);
  }
};

const callClaude = async (prompt) => {
  if (!process.env.ANTHROPIC_API_KEY) return callCli(prompt);
  const apiKey = requireEnv('ANTHROPIC_API_KEY');
  const res = await fetch('https://api.anthropic.com/v1/messages', {
    method: 'POST',
    headers: {
      'content-type': 'application/json',
      'x-api-key': apiKey,
      'anthropic-version': '2023-06-01',
    },
    body: JSON.stringify({
      model: MODEL,
      max_tokens: 4000,
      messages: [{ role: 'user', content: prompt }],
    }),
  });
  const body = await res.text();
  if (!res.ok) fail(`Anthropic HTTP ${res.status}: ${body.slice(0, 300)}`);
  const data = JSON.parse(body);
  const text = (data.content || []).filter((part) => part.type === 'text').map((part) => part.text).join('');
  const jsonText = extractJson(text);
  try {
    return JSON.parse(jsonText);
  } catch {
    fail(`model không trả JSON hợp lệ: ${text.slice(0, 300)}`);
  }
};

const validate = (article, category) => {
  if (!article?.title || !article?.content_html) fail('bài thiếu title/content_html');
  if (article.content_html.length < 500) fail(`content_html quá ngắn: ${article.content_html.length}`);
  const slugs = CATEGORIES;
  if (!slugs.includes(article.category_slug)) article.category_slug = category;
  if (!article.excerpt) article.excerpt = article.content_html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200);
  return article;
};

const publish = async (article) => {
  const token = requireEnv('OSCAR_BLOG_API_TOKEN');
  const res = await fetch(`${SITE}/wp-json/oscar/v1/blog/create`, {
    method: 'POST',
    headers: { 'content-type': 'application/json', authorization: `Bearer ${token}` },
    body: JSON.stringify({
      title: article.title,
      content_html: article.content_html,
      excerpt: article.excerpt,
      category_slug: article.category_slug,
      featured_image_url: article.featured_image_url || undefined,
      dry_run: DRY_RUN,
    }),
  });
  const body = await res.text();
  if (!res.ok) fail(`webhook HTTP ${res.status}: ${body.slice(0, 400)}`);
  return JSON.parse(body);
};

const postToFacebook = async (article, url) => {
  const pageId = process.env.FB_PAGE_ID;
  const pageToken = process.env.FB_PAGE_TOKEN;
  if (!pageId || !pageToken) {
    console.log('[blog-daily] bỏ qua Facebook (thiếu FB_PAGE_ID/FB_PAGE_TOKEN)');
    return null;
  }
  const res = await fetch(`https://graph.facebook.com/v21.0/${pageId}/feed`, {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify({
      message: `${article.title}\n\n${article.excerpt}`,
      link: url,
      access_token: pageToken,
    }),
  });
  const body = await res.text();
  if (!res.ok) {
    console.error(`[blog-daily] Facebook HTTP ${res.status}: ${body.slice(0, 300)}`);
    return null;
  }
  return JSON.parse(body);
};

const main = async () => {
  const state = readState();
  const category = pickCategory(state.history);
  const pool = ['danh-gia-san-pham', 'so-sanh'].includes(category) ? await fetchProducts() : [];
  const focus = pool.length ? pool[Math.floor(Math.random() * pool.length)] : null;
  const products = focus ? [focus] : [];
  console.log(`[blog-daily] category=${category} product=${focus?.id || '-'} dryRun=${DRY_RUN}`);

  const article = validate(await callClaude(buildPrompt(category, products, state.history)), category);
  if (focus && (focus.image || focus.image_webp)) {
    article.featured_image_url = focus.image_webp || focus.image;
  }
  console.log(`[blog-daily] title="${article.title}" html=${article.content_html.length} chars`);

  const result = await publish(article);
  console.log(`[blog-daily] web ${result.post_status} ${result.post_url} invariants=${JSON.stringify(result.invariants)}`);

  if (!DRY_RUN) {
    const fb = await postToFacebook(article, result.post_url);
    if (fb?.id) console.log(`[blog-daily] facebook post id=${fb.id}`);
    state.history.push({ date: new Date().toISOString().slice(0, 10), category, title: article.title });
    writeState(state);
  }
};

main().catch((error) => fail(error?.stack || String(error)));
