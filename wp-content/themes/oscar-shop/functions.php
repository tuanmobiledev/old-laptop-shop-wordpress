<?php
/**
 * Theme bootstrap for the original OSCAR React storefront.
 */

defined('ABSPATH') || exit;

function oscar_shop_setup(): void
{
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('woocommerce');
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');
}
add_action('after_setup_theme', 'oscar_shop_setup');

/**
 * Boss 2026-11-07: /blog/ giờ là trang archive thật (page-blog.php render
 * server-side) để Google có hub link tới 146 bài viết. Redirect cũ về /#blog
 * đã bỏ — nếu bật lại thì 146 bài quay về trạng thái chỉ có sitemap trỏ tới.
 */

function oscar_shop_asset_version(string $relative): string
{
    $file = get_template_directory() . '/' . ltrim($relative, '/');
    return is_file($file) ? (string) filemtime($file) : wp_get_theme()->get('Version');
}

function oscar_shop_enqueue_assets(): void
{
    if (is_admin()) {
        return;
    }

    wp_enqueue_style(
        'oscar-storefront',
        get_template_directory_uri() . '/assets/index-5wwRE_1Q.css',
        [],
        oscar_shop_asset_version('assets/index-5wwRE_1Q.css')
    );
    // Boss 2026-08-04 Bug #6/#7 root cause: NO `?ver=` here.
    // Vite puts content hash in filename (index-mu3NJSkr.js), so URL is already
    // cache-busted. Adding a query string via wp_enqueue_script makes the browser
    // see TWO different URLs for the same module (one with `?ver=`, one without
    // from lazy chunks' relative imports). Browsers treat them as separate
    // module instances → React 19 loads twice → 2 `__reactContainer$*` keys →
    // 2 DOM roots → error boundary duplicates main content + DOM mismatch.
    // Boss 2026-08-04 woff2/fonts fix: vite.config.js `base: /wp-content/themes/oscar-shop/`
    // makes @font-face and module preload URLs absolute under theme folder.
wp_enqueue_script(
        'oscar-storefront',
        get_template_directory_uri() . '/assets/index-Db3aPr-A.js',
        [],
        null,
        true
    );
}
add_action('wp_enqueue_scripts', 'oscar_shop_enqueue_assets');
add_filter('script_loader_tag', static function (string $tag, string $handle): string {
    return $handle === 'oscar-storefront'
        ? str_replace('<script ', '<script type="module" crossorigin ', $tag)
        : $tag;
}, 10, 2);

/**
 * Boss 2026-09-02: Strip ?ver= query strings from script/style URLs.
 * Complements the existing L51 rule (no ?ver= on oscar-storefront).
 * This filter strips it from WordPress core + plugin assets
 * (jquery, wp-embed, wc, yoast, etc.) for the same privacy / cleaner-HTML
 * reason. Vite-built assets already have content hash in filename
 * (Cr7l7e00, B7JuEUM4) so removing ?ver= does not affect cache busting.
 *
 * Boss 2026-09-02 (also): Remove <meta name="generator"> to fully hide
 * WP version. Complements the ?ver= strip above (script/style URLs).
 */
function oscar_shop_strip_ver_query(string $src): string
{
    return remove_query_arg('ver', $src);
}
add_filter('script_loader_src', 'oscar_shop_strip_ver_query', 15);
add_filter('style_loader_src', 'oscar_shop_strip_ver_query', 15);
remove_action('wp_head', 'wp_generator');

/**
 * Boss 2026-09-03 (perf audit): SPA storefront does not use jQuery or any
 * WooCommerce frontend scripts (cart, add-to-cart, blockUI, js-cookie,
 * sourcebuster, order-attribution) or WC frontend styles. They were
 * collectively costing ~150KB JS + ~30KB CSS and blocked the render path
 * (long tasks ~855ms mobile, 969ms desktop measured via Playwright).
 * Dequeue at priority 999 so we run AFTER every plugin's enqueue.
 * Admin still loads them: `is_admin()` guard below.
 */
add_action('wp_enqueue_scripts', static function (): void {
    if (is_admin()) {
        return;
    }
    wp_dequeue_script('jquery');
    wp_deregister_script('jquery');
    wp_dequeue_script('jquery-migrate');
    wp_deregister_script('jquery-migrate');
    wp_dequeue_script('wc-add-to-cart');
    wp_dequeue_script('wc-jquery-blockui');
    wp_dequeue_script('js-cookie');
    wp_dequeue_script('sourcebuster');
    wp_dequeue_script('order-attribution');
    wp_dequeue_style('wc-blocks-style');
    wp_dequeue_style('woocommerce-smallscreen');
    wp_dequeue_style('woocommerce-general');
    wp_dequeue_style('woocommerce-layout');
}, 999);

function oscar_shop_frontend_config(): void
{
    if (is_admin()) {
        return;
    }
    $config = [
        'homeUrl' => home_url('/'),
        'restUrl' => esc_url_raw(rest_url('oscar/v1/')),
        'nonce' => wp_create_nonce('wp_rest'),
        'themeUrl' => get_template_directory_uri(),
        'wooEnabled' => class_exists('WooCommerce'),
    ];
    echo '<script>window.OSCAR_WP=' . wp_json_encode($config) . ';</script>' . "\n";
}
add_action('wp_head', 'oscar_shop_frontend_config', 1);

// Boss 2026-11-16: Meta (Facebook) Pixel, id mac dinh 1600415755188613.
// Co the doi bang option 'oscar_fb_pixel_id' (khong can build lai) hoac hang so
// OSCAR_FB_PIXEL_ID trong wp-config.php.
// Base code in o day; SPA fires PageView + standard events tu src/tracking.js.
function oscar_meta_pixel(): void
{
    $pixel_id = (string) get_option('oscar_fb_pixel_id', '1600415755188613');
    if ($pixel_id === '' && defined('OSCAR_FB_PIXEL_ID')) {
        $pixel_id = (string) OSCAR_FB_PIXEL_ID;
    }
    $pixel_id = preg_replace('/[^0-9]/', '', $pixel_id);
    // Pixel ID is 15-16 digits; anything else means "not configured yet".
    if (strlen($pixel_id) < 14) {
        return;
    }
    ?>
<!-- Meta Pixel Code -->
<script>
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init','<?php echo esc_js($pixel_id); ?>');
fbq('track','PageView');
</script>
<noscript><img height="1" width="1" alt="" style="display:none"
src="https://www.facebook.com/tr?id=<?php echo esc_attr($pixel_id); ?>&amp;ev=PageView&amp;noscript=1"/></noscript>
<!-- End Meta Pixel Code -->
    <?php
}
add_action('wp_head', 'oscar_meta_pixel', 2);

function oscar_shop_resource_hints(array $urls, string $relation_type): array
{
    if ($relation_type === 'preconnect') {
        $urls[] = ['href' => 'https://maps.google.com', 'crossorigin' => 'anonymous'];
    }
    return $urls;
}
add_filter('wp_resource_hints', 'oscar_shop_resource_hints', 10, 2);

function oscar_shop_document_title(string $title): string
{
    // Boss 2026-09-03: WP's document_title_parts splits on ' - ' separator. Embedding the
    // separator inside the string ("Laptop OSCAR Thủ Đức - Laptop cũ...") makes WP treat
    // the first half as the page title and drop the rest, leaving a trailing dash in
    // <title> / og:image:alt. Return a single clean phrase for homepage + rtrim any
    // trailing separators from other titles as a safety net.
    if (is_front_page()) {
        return 'OSCAR - LAPTOP THỦ ĐỨC';
    }
    return trim(rtrim($title, " \t\n\r\0\x0B-–—|·"));
}
add_filter('pre_get_document_title', 'oscar_shop_document_title');

function oscar_shop_rewrites(): void
{
    // Boss 2026-08-25: whitelist chỉ /san-pham/<slug>-p<id>/. Mọi URL khác (warranty,
    // returns, delivery, policy, cart, checkout, my-account, /shop/, /blog/, …) được
    // xử lý bởi mu-plugin oscar-whitelist-redirect.php → silent redirect về homepage.
    // Hash routes (#warranty, #returns, ...) được SPA bundle tự render; server-side
    // không cần rewrite rule vì browser strip hash trước khi request.
    add_rewrite_rule('^san-pham/.+-p([0-9]+)/?$', 'index.php?oscar_product_id=$matches[1]', 'top');
}
add_action('init', 'oscar_shop_rewrites');
add_action('after_switch_theme', static function (): void {
    oscar_shop_rewrites();
    flush_rewrite_rules();
});
// Boss 2026-11-09: rewrite rule PDP biến mất sau vài lần restart container
// (wp-init activate plugin/theme → flush đè bằng bộ rule thiếu rule của theme)
// → toàn bộ /san-pham/<slug>-pN/ trả 404. Tự flush lại 1 lần mỗi khi đổi version.
add_action('init', static function (): void {
    $version = '2026-11-09-pdp-rewrite-1';
    if (get_option('oscar_rewrite_version') !== $version) {
        flush_rewrite_rules(false);
        update_option('oscar_rewrite_version', $version);
    }
}, 999);
add_filter('query_vars', static function (array $vars): array {
    $vars[] = 'oscar_product_id';
    $vars[] = 'oscar_app_route';
    return $vars;
});
add_action('pre_get_posts', static function (WP_Query $query): void {
    if (!$query->is_main_query()) {
        return;
    }
    // Boss 2026-08-24: when oscar_app_route is set, WP's main query defaults to fetching
    // latest posts (is_home=true) which sets is_home/is_front flags and renders wrong
    // title/content. Clear those flags so theme's index.php renders the SPA shell only.
    //
    // Boss 2026-09-16: extend to also clear on PDP (oscar_product_id > 0). Without this,
    // PDP page inherits is_home=1 + is_front_page=1 (because show_on_front=posts on DEV),
    // causing oscar_shop_meta to emit a stray <link rel="canonical" href="/"> alongside
    // the correct self-canonical — Google saw PDP as duplicate of homepage.
    if (get_query_var('oscar_app_route') || (int) get_query_var('oscar_product_id') > 0) {
        $query->is_home = false;
        $query->is_front = false;
        $query->is_front_page = false;
        $query->is_page = false;
        $query->is_singular = false;
        $query->is_archive = false;
    }
});
add_filter('document_title_parts', static function (array $parts): array {
    // Boss 2026-08-24: suppress "Home" title default when SPA is in charge
    if (get_query_var('oscar_app_route')) {
        return ['Oscar Shop'];
    }
    return $parts;
}, 10, 1);
add_filter('template_include', static function (string $template): string {
    if (get_query_var('oscar_product_id') || get_query_var('oscar_app_route')) {
        return get_template_directory() . '/index.php';
    }
    // Force SPA mount on WC cart/checkout/my-account pages so React handles them
    // (page-{slug}.php / page.php / WC block template would render coming-soon or placeholder)
    if (function_exists('is_cart') && (function_exists('is_page') && (is_page('cart') || is_page('checkout') || is_page('my-account')))) {
        return get_template_directory() . '/index.php';
    }
    return $template;
});
add_filter('pre_handle_404', static function ($preempt, WP_Query $query) {
    return get_query_var('oscar_app_route') ? true : $preempt;
}, 10, 2);
add_action('template_redirect', static function (): void {
    if (get_query_var('oscar_app_route') && is_404()) {
        global $wp_query;
        $wp_query->is_404 = false;
        status_header(200);
    }
}, 0);

function oscar_shop_redirect_canonical($redirect_url, $requested_url)
{
    // Boss 2026-09-16: also check REQUEST_URI as fallback — get_query_var() returns
    // empty in some contexts (e.g. redirect_canonical fires before main query is
    // fully populated for OSCAR IDs without WC backing like p1021 INACTIVE).
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $uri = strtok($uri, '?');
    $is_osc_route = (bool) get_query_var('oscar_product_id')
        || (bool) get_query_var('oscar_app_route')
        || preg_match('#/san-pham/.+?-p\d+/?$#', $uri);
    return $is_osc_route ? false : $redirect_url;
}
add_filter('redirect_canonical', 'oscar_shop_redirect_canonical', 10, 2);

/**
 * Boss 2026-09-16: ngăn Yoast emit canonical sai cho SPA routes + PDP.
 * oscar_shop_meta() đã tự emit canonical đúng từ REQUEST_URI ở priority 1.
 * Filter này suppress Yoast khi:
 *   - route là SPA (oscar_app_route set): /warranty, /returns, /delivery, /policy, /#home, ...
 *   - đang render PDP (oscar_product_id > 0): /san-pham/{slug}-p{id}/
 *
 * Bug pre-2026-09-16: filter chỉ check oscar_app_route → PDP vẫn bị Yoast emit thêm
 *   2 canonical sai về `/`, làm Google merge PDP vào homepage → không index.
 *
 * Blog (/blog/{slug}/): is_singular('post') → Yoast vẫn xử lý (canonical self đúng).
 */
add_filter('locale', static function ($locale) {
    // Boss 2026-11-08: site chua set WPLANG -> Yoast in og:locale en_US.
    return is_admin() ? $locale : 'vi';
});

add_filter('wpseo_canonical', static function ($canonical) {
    // Boss 2026-11-08: thêm home — oscar_shop_meta() đã in canonical home_url('/'),
    // Yoast in thêm thẻ thứ 2 sau khi DB reset.
    if (is_front_page() || is_home()
        || get_query_var('oscar_app_route') || (int) get_query_var('oscar_product_id') > 0) {
        return false; // trả false → Yoast skip output hoàn toàn
    }
    return $canonical;
}, 5);

/**
 * Bridge: WP rewrite -> SPA hash router.
 *
 * The SPA bundle routes via `window.location.hash` (e.g. `#warranty`, `#returns`,
 * `#delivery`, `#policy`). When WP rewrite rules expose clean URLs like `/warranty`
 * or `/chinh-sach-bao-hanh`, they set the `oscar_app_route` query var, but the SPA
 * does not know about that var — it only watches the URL hash.
 *
 * Implementation lives in inc/route-bridge.php. We require it here so the bridge
 * is loaded with the theme.
 */
require_once get_template_directory() . '/inc/route-bridge.php';

function oscar_shop_meta(): void
{
    if (is_admin()) {
        return;
    }

    $cover       = get_template_directory_uri() . '/assets/images/oscar-cover.webp';
    $description = '';
    $og_type     = 'website';
    $page_image  = $cover;
    $page_title  = '';
    $page_url    = '';
    $product     = null;

    if (is_front_page() || is_home()) {
        $description = get_bloginfo('description', 'display');
        if (!$description) {
            $description = 'Laptop OSCAR Thủ Đức chuyên mua bán, sửa chữa và nâng cấp laptop/PC';
        }
        $page_title = wp_get_document_title();
        $page_url   = home_url('/');
    } elseif (
        (function_exists('is_product') && is_product())
        || (int) get_query_var('oscar_product_id') > 0
    ) {
        if (function_exists('oscar_seo_resolve_product')) {
            $product = oscar_seo_resolve_product();
        } elseif (function_exists('is_product') && is_product()) {
            global $post;
            if ($post && $post->post_type === 'product' && function_exists('wc_get_product')) {
                $product = wc_get_product($post->ID);
            }
        }
        if ($product) {
            $desc_raw    = wp_strip_all_tags($product->get_short_description() ?: $product->get_description());
            $description = trim(preg_replace('/\s+/', ' ', $desc_raw));
            $page_title  = $product->get_name();
            // Boss 2026-10-27 (GSC audit): og:url từng trỏ /product/<slug>/ (URL cũ,
            // 301 sang /san-pham/<slug>-pN/) trong khi canonical trỏ /san-pham/.
            // Mismatch này là tín hiệu canonical sai + share Facebook/Zalo ra URL cũ.
            // Dùng đúng URL canonical (/san-pham/<slug>-p<N>/) cho og:url.
            $page_url = get_permalink($product->get_id());
            $oscar_source_id = (int) get_post_meta($product->get_id(), '_oscar_source_id', true);
            $product_slug    = (string) get_post_field('post_name', $product->get_id());
            if ($oscar_source_id > 0 && $product_slug !== '') {
                $page_url = home_url('/san-pham/' . $product_slug . '-p' . $oscar_source_id . '/');
            }
            $image_id    = $product->get_image_id();
            $image_url   = $image_id ? wp_get_attachment_image_url($image_id, 'full') : null;
            if ($image_url) {
                $page_image = $image_url;
            }
            $og_type = 'product';
        }
    } elseif (is_singular('post')) {
        $post = get_post();
        if ($post) {
            $excerpt    = $post->post_excerpt ?: $post->post_content;
            $description = trim(wp_strip_all_tags($excerpt));
            $page_title  = get_the_title($post);
            $page_url    = get_permalink($post);
            $thumb_id    = get_post_thumbnail_id($post);
            $thumb_url   = $thumb_id ? wp_get_attachment_image_url($thumb_id, 'full') : null;
            if ($thumb_url) {
                $page_image = $thumb_url;
            }
            $og_type = 'article'; // Boss 2026-08-25: blog posts must be og:type=article for proper social card.
        }
    } elseif (is_page()) {
        $post = get_post();
        if ($post) {
            $description = trim(wp_strip_all_tags($post->post_content));
            $page_title  = get_the_title($post);
            $page_url    = get_permalink($post);
        }
    }

    if (!$description) {
        $description = get_bloginfo('description', 'display') ?: 'Laptop OSCAR Thủ Đức';
    }
    $description = mb_substr(trim(preg_replace('/\s+/', ' ', $description)), 0, 160);

    if (!$page_title) {
        $page_title = wp_get_document_title();
    }
    if (!$page_url) {
        $page_url = home_url(add_query_arg(null, null));
    }
    $page_url = wp_normalize_path($page_url);

    // Boss 2026-11-07: trang WP (page 922 /blog/) do Yoast quản meta description
    // (oscar-yoast-fix.php set qua wpseo_metadesc). Theme không in thêm thẻ thứ 2 —
    // trước đây /blog/ có 2 thẻ, Google lấy thẻ đầu.
    // Boss 2026-11-08: home để Yoast in description (trước đây in 2 thẻ sau DB reset).
    if (!is_page() && !is_front_page() && !is_home()) {
        echo '<meta name="description" content="' . esc_attr($description) . '">' . "\n";
    }
    echo '<meta name="theme-color" content="#f15a24">' . "\n";
    echo '<meta property="og:type" content="' . esc_attr($og_type) . '">' . "\n";
    echo '<meta property="og:locale" content="vi_VN">' . "\n";
    echo '<meta property="og:site_name" content="Laptop OSCAR Thủ Đức">' . "\n";
    echo '<meta property="og:image" content="' . esc_url($page_image) . '">' . "\n";
    if ($page_title) {
        echo '<meta property="og:image:alt" content="' . esc_attr($page_title) . '">' . "\n";
    }
    // Boss 2026-11-08: home de Yoast in og:title (truoc day in 2 the).
    if ($page_title && !is_front_page() && !is_home()) {
        echo '<meta property="og:title" content="' . esc_attr($page_title) . '">' . "\n";
    }
    if ($page_url) {
        echo '<meta property="og:url" content="' . esc_url($page_url) . '">' . "\n";
    }
    if ($og_type === 'product' && $product) {
        $price = (float) $product->get_price();
        if ($price > 0) {
            $int_price = (string) (int) round($price);
            echo '<meta property="product:price:amount" content="' . esc_attr($int_price) . '">' . "\n";
            echo '<meta property="product:price:currency" content="VND">' . "\n";
        }
        $stock = $product->get_stock_status();
        if ($stock === 'instock') {
            echo '<meta property="product:availability" content="in stock">' . "\n";
        } elseif ($stock === 'outofstock') {
            echo '<meta property="product:availability" content="out of stock">' . "\n";
        }
    }
    // Boss 2026-09-16: emit canonical for true home + SPA routes only. PDP path is
    // handled by oscar_seo_inject_canonical (priority 1) and Yoast is suppressed
    // via the wpseo_canonical filter above.
    //
    // Defense-in-depth: also exclude PDP. The `pre_get_posts` hook above already
    // resets is_home/is_front flags on PDP, but if that hook ever regresses, this
    // guard ensures PDP doesn't get a stray canonical=/ from this branch.
    if ((is_front_page() || is_home()) && (int) get_query_var('oscar_product_id') <= 0) {
        echo '<link rel="canonical" href="' . esc_url(home_url('/')) . '">' . "\n";
    } elseif (get_query_var('oscar_app_route')) {
        // Boss 2026-09-02: SPA routes (/san-pham/, /blog/, /chinh-sach-ban-hang/, …) không
        // match bất kỳ WP page/post object nào → Yoast fallback về home_url('/'). Trước
        // đây /san-pham/ canonical = /, Google deindex toàn bộ product list. Inject
        // canonical theo REQUEST_URI thực để mỗi SPA route có canonical duy nhất.
        $canonical_path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        echo '<link rel="canonical" href="' . esc_url(home_url($canonical_path)) . '">' . "\n";
    }
    echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
    if ($page_title) {
        echo '<meta name="twitter:title" content="' . esc_attr($page_title) . '">' . "\n";
    }
    echo '<meta name="twitter:description" content="' . esc_attr($description) . '">' . "\n";
    echo '<meta name="twitter:image" content="' . esc_url($page_image) . '">' . "\n";
    echo '<link rel="icon" type="image/x-icon" href="' . esc_url(get_template_directory_uri() . '/assets/favicon.ico') . '">' . "\n";
    echo '<link rel="icon" type="image/webp" href="' . esc_url(get_template_directory_uri() . '/assets/images/oscar-avatar.webp') . '">' . "\n";
}
add_action('wp_head', 'oscar_shop_meta', 5);

/**
 * Boss 2026-08-25: Blog phase — emit JSON-LD BlogPosting schema for single
 * posts. Complement to existing microdata (itemprop) in single.php. Helps
 * Google rich-result eligibility (Article card, headline image in SERP).
 */
function oscar_shop_blog_posting_schema(): void
{
    if (is_admin() || !is_singular('post')) {
        return;
    }
    $post = get_post();
    if (!$post) {
        return;
    }
    $thumb_id  = get_post_thumbnail_id($post);
    $image_url = $thumb_id ? wp_get_attachment_image_url($thumb_id, 'full') : null;
    $excerpt   = $post->post_excerpt ?: wp_strip_all_tags($post->post_content);
    $excerpt   = trim(preg_replace('/\s+/', ' ', $excerpt));
    $excerpt   = mb_substr($excerpt, 0, 200);

    $schema = [
        '@context'         => 'https://schema.org',
        '@type'            => 'BlogPosting',
        'headline'         => get_the_title($post),
        'description'      => $excerpt,
        'url'              => get_permalink($post),
        'datePublished'    => get_the_date('c', $post),
        'dateModified'     => get_the_modified_date('c', $post),
        'mainEntityOfPage' => get_permalink($post),
        'author'           => [
            '@type' => 'Organization',
            'name'  => 'Laptop OSCAR Thủ Đức',
            'url'   => home_url('/'),
        ],
        'publisher'        => [
            '@type' => 'Organization',
            'name'  => 'Laptop OSCAR Thủ Đức',
            'logo'  => [
                '@type' => 'ImageObject',
                'url'   => get_template_directory_uri() . '/assets/images/oscar-avatar.webp',
            ],
        ],
    ];
    if ($image_url) {
        $schema['image'] = $image_url;
    }

    echo '<script type="application/ld+json">' . wp_json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>' . "\n";
}
add_action('wp_head', 'oscar_shop_blog_posting_schema', 6);

/**
 * Boss 2026-08-25: Blog phase P1 — extract H2/H3 table-of-contents from post content.
 * WP auto-adds slugified IDs lúc render via wp_filter_content_tags / heading_anchors.
 * Trong raw post_content H2/H3 chưa có id → dùng sanitize_title() (Vietnamese-aware)
 * để tính đúng slug mà WP sẽ gắn vào heading khi render.
 * Returns array of [level, id, text]; empty array if no headings.
 */
function oscar_blog_extract_toc(string $content): array
{
    $items = [];
    // Match H2/H3 không có id (raw post_content); cho phép nội dung xuống dòng.
    if (preg_match_all('/<(h[23])[^>]*>(.+?)<\/\1>/is', $content, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $level = (int) substr($m[1], 1); // 2 hoặc 3
            $text  = trim(wp_strip_all_tags($m[2]));
            $id    = sanitize_title($text);
            if ($level >= 2 && $level <= 3 && $id && $text) {
                $items[] = compact('level', 'id', 'text');
            }
        }
    }
    return $items;
}

/**
 * Boss 2026-08-25: Blog phase P1 — return share URLs for FB + Zalo + copy link.
 */
function oscar_blog_share_links(): array
{
    $url   = get_permalink();
    $title = get_the_title();
    return [
        'facebook' => 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($url),
        'zalo'     => 'https://sp.zalo.me/shareInline?url=' . rawurlencode($url),
        'copy_url' => $url,
        'title'    => $title,
    ];
}

/*
 * Xác thực website Zalo (2026-12-09): in thẻ meta vào <head>.
 */
add_action('wp_head', function () {
    echo '<meta name="zalo-platform-site-verification" content="KDIW1PFX9mbEmQWriCi4CtU_l0oRocvIE3Kt" />' . "\n";
}, 2);

/*
 * GSC 2026-12-15: "Merchant listing — missing global identifier".
 * Them mpn (model) + brand cho moi PDP; khong co gtin vi may cu.
 */
add_filter('oscar_seo_product_jsonld', function ($payload, $product) {
    $name = (string) ($payload['name'] ?? '');
    $brand = (string) ($payload['brand']['name'] ?? '');
    if ($brand === '' && $name !== '') {
        foreach (['Microsoft', 'Surface', 'Dell', 'Lenovo', 'ThinkPad', 'Asus', 'Acer', 'MSI', 'Apple', 'HP', 'LG', 'Samsung'] as $b) {
            if (stripos($name, $b) !== false) {
                $brand = ($b === 'Surface' || $b === 'ThinkPad') ? ($b === 'Surface' ? 'Microsoft' : 'Lenovo') : $b;
                $payload['brand'] = ['@type' => 'Brand', 'name' => $brand];
                break;
            }
        }
    }
    if ($brand === '' && $product instanceof WC_Product && has_term('phu-kien', 'product_cat', $product->get_id())) {
        $brand = 'Unbranded';
        $payload['brand'] = ['@type' => 'Brand', 'name' => $brand];
    }
    if ($brand !== '' && $name !== '') {
        $model = trim(preg_replace('/\s*[|\x{2013}].*$/u', '', $name));
        $model = trim(preg_replace('/^' . preg_quote($brand, '/') . '\s*/iu', '', $model));
        if ($model !== '') {
            $payload['mpn'] = $model;
        }
    }
    if ($product instanceof WC_Product && isset($payload['offers']) && is_array($payload['offers'])) {
        $st = $product->get_stock_status();
        $payload['offers']['availability'] = $st === 'instock'
            ? 'https://schema.org/InStock'
            : ($st === 'onbackorder' ? 'https://schema.org/BackOrder' : 'https://schema.org/OutOfStock');
    }
    return $payload;
}, 10, 2);

/*
 * GSC 2026-12-15: bundle React tu chen <script id="product-ld"> Product JSON-LD
 * thieu shippingDetails/hasMerchantReturnPolicy -> Google thay 2 Product node.
 * Xoa node do sau khi app mount; server-side oscar-seo-product-ld la ban duy nhat.
 */
add_action('wp_head', function () {
    ?>
<script>
(function(){
  function kill(n){
    if(n && n.nodeType===1 && n.tagName==='SCRIPT' && n.id==='product-ld'){ n.remove(); return true; }
    return false;
  }
  var mo=new MutationObserver(function(ms){
    for(var i=0;i<ms.length;i++){ var a=ms[i].addedNodes; for(var j=0;j<a.length;j++) kill(a[j]); }
  });
  mo.observe(document.documentElement,{childList:true,subtree:true});
  document.addEventListener('DOMContentLoaded',function(){ var n=document.getElementById('product-ld'); if(n) n.remove(); });
})();
</script>
    <?php
}, 99);
