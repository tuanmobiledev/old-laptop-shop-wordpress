<?php
/**
 * Plugin Name: OSCAR SEO
 * Description: Server-side Product JSON-LD, canonical link fix, dynamic og:image, product-title, and image sitemap endpoint.
 * Author: OSCAR Thủ Đức
 */

defined('ABSPATH') || exit;

/**
 * Resolve product from current request — handles both:
 *  - canonical /product/<slug>/  (is_product())
 *  - custom    /san-pham/<slug>-pN/  (oscar_product_id query var)
 */
function oscar_seo_resolve_product() {
    if (function_exists('is_product') && is_product()) {
        global $post;
        if ($post && $post->post_type === 'product') {
            return function_exists('wc_get_product') ? wc_get_product($post->ID) : null;
        }
    }
    $source_id = (int) get_query_var('oscar_product_id');
    if ($source_id > 0) {
        $posts = get_posts([
            'post_type'      => 'product',
            'meta_key'       => '_oscar_source_id',
            'meta_value'     => (string) $source_id,
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]);
        if ($posts && function_exists('wc_get_product')) {
            return wc_get_product($posts[0]);
        }
    }
    return null;
}

/**
 * Server-side Product JSON-LD — replaces client-side injected #product-ld.
 * Priority 6 → after frontend-config (priority 1) and theme meta (priority 5).
 */
add_action('wp_head', 'oscar_seo_product_jsonld', 6);
function oscar_seo_product_jsonld() {
    if (is_admin()) return;
    $product = oscar_seo_resolve_product();
    if (!$product || !is_object($product)) return;

    $name    = $product->get_name();
    $desc    = wp_strip_all_tags($product->get_short_description() ?: $product->get_description());
    $sku     = $product->get_sku();
    $brand   = $product->get_meta('_oscar_brand') ?: ($product->get_attribute('pa_brand') ?: '');
    $price   = (float) $product->get_price();
    $regular = (float) $product->get_regular_price();
    $stock   = $product->get_stock_status();

    $image_ids = array_filter(array_merge(
        [$product->get_image_id()],
        (array) $product->get_gallery_image_ids()
    ));
    $image_urls = [];
    foreach ($image_ids as $id) {
        $u = wp_get_attachment_image_url($id, 'full');
        if ($u) $image_urls[] = $u;
    }
    if (!$image_urls) {
        $image_urls = [wc_placeholder_img_src()];
    }

    $canonical = get_permalink($product->get_id());

    $payload = [
        '@context'    => 'https://schema.org',
        '@type'       => 'Product',
        'name'        => $name,
        'description' => mb_substr($desc, 0, 5000),
        'sku'         => $sku ?: null,
        'image'       => $image_urls,
        'offers'      => [
            '@type'         => 'Offer',
            'url'           => $canonical,
            'priceCurrency' => 'VND',
            'price'         => $price,
            'availability'  => $stock === 'instock'
                ? 'https://schema.org/InStock'
                : 'https://schema.org/PreOrder',
            // Boss 2026-08-26: respect category — laptop-moi uses NewCondition, laptop-cu uses UsedCondition.
            // Previously hard-coded UsedCondition, which made Google rich-result reports flag every
            // "Máy mới" product as misleading structured data.
            'itemCondition' => has_term('laptop-moi', 'product_cat', $product->get_id())
                ? 'https://schema.org/NewCondition'
                : 'https://schema.org/UsedCondition',
            // Boss 2026-11-05: GSC merchant-listing warnings — validFrom + shipping + return policy.
            'validFrom'     => gmdate('c', strtotime($product->get_date_modified() ?: 'now')),
            'shippingDetails' => [
                '@type'                => 'OfferShippingDetails',
                'shippingRate'         => ['@type' => 'MonetaryAmount', 'value' => 0, 'currency' => 'VND'],
                'shippingDestination'  => ['@type' => 'DefinedRegion', 'addressCountry' => 'VN'],
                'deliveryTime'         => [
                    '@type'        => 'ShippingDeliveryTime',
                    'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 1, 'unitCode' => 'DAY'],
                    'transitTime'  => ['@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => 3, 'unitCode' => 'DAY'],
                ],
            ],
            'hasMerchantReturnPolicy' => [
                '@type'                => 'MerchantReturnPolicy',
                'applicableCountry'    => 'VN',
                'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
                'merchantReturnDays'   => 7,
                'returnMethod'         => 'https://schema.org/ReturnInStore',
                'returnFees'           => 'https://schema.org/FreeReturn',
            ],
        ],
    ];
    if ($brand) {
        $payload['brand'] = ['@type' => 'Brand', 'name' => $brand];
    }
    if ($regular > 0 && $regular > $price) {
        $payload['offers']['priceValidUntil'] = gmdate('Y-m-d', strtotime('+1 year'));
    }
    $payload = array_filter($payload, static fn($v) => $v !== null && $v !== []);
    $payload = apply_filters('oscar_seo_product_jsonld', $payload, $product);

    echo '<script type="application/ld+json" id="oscar-seo-product-ld">' . wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>' . "\n";
}

/**
 * Canonical link for /san-pham/<slug>-pN/ — self-reference (points to current URL).
 *
 * Boss 2026-09-07: previously used get_permalink() → /product/<slug>/, which created a
 * canonical↔redirect loop with /product/<slug>/ → 301 → /san-pham/<slug>-pN/.
 * Google kept re-following canonical and never resolved → 0/124 PDPs indexed.
 * Fix: build canonical manually to MATCH the current /san-pham/<slug>-pN/ URL.
 */
add_action('wp_head', 'oscar_seo_inject_canonical', 1);
function oscar_seo_inject_canonical() {
    if (is_admin()) return;
    // Parse URL directly — get_query_var() returns empty at wp_head time on this site
    // (probably $wp_query already replaced by a fresh default-initialised instance by
    // the time the SPA template renders head). REQUEST_URI is the source of truth.
    // Strip query string first (e.g. ?nocache=... in testing, fbclid=... in production).
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $uri = strtok($uri, '?');
    if (!preg_match('#/san-pham/.+?-p(\d+)/?$#', $uri, $m)) return;
    $source_id = (int) $m[1];
    if ($source_id <= 0) return;
    $posts = get_posts([
        'post_type'      => 'product',
        'meta_key'       => '_oscar_source_id',
        'meta_value'     => (string) $source_id,
        'posts_per_page' => 1,
        'fields'         => 'ids',
    ]);
    if (!$posts) {
        // Boss 2026-09-16: OSCAR ID không có WC product backing (vd p1021 INACTIVE).
        // URL vẫn được rewrite rule match → oscar_product_id set → nhưng WP không tìm
        // thấy WC post. Trước đây function bail silently → title=home + canonical=/.
        // Google thấy content rỗng + canonical=/ → soft-404. Emit noindex để Google
        // bỏ qua URL này hoàn toàn.
        echo '<meta name="robots" content="noindex, follow">' . "\n";
        return;
    }
    $post_id   = (int) $posts[0];
    $post_slug = (string) get_post_field('post_name', $post_id);
    if ($post_slug === '') return;
    $real = home_url('/san-pham/' . $post_slug . '-p' . $source_id . '/');
    remove_action('wp_head', 'rel_canonical');
    echo '<link rel="canonical" href="' . esc_url($real) . '" />' . "\n";
}

/**
 * Dynamic <title> for /san-pham/<slug>-pN/ permalink.
 */
add_filter('pre_get_document_title', 'oscar_seo_product_title', 20);
function oscar_seo_product_title($title) {
    if (is_admin()) return $title;
    $product = oscar_seo_resolve_product();
    if (!$product) return $title;
    // 2026-11-23: tên Nhanh dài 91-160 ký tự, Google cắt. Giữ ≤65 ký tự, cắt theo
    // ranh giới từ (audit SEO 23/11: 97/97 trang sản phẩm vượt ngưỡng).
    $suffix = ' – Laptop OSCAR';
    $budget = 65 - mb_strlen($suffix);
    $name   = trim(preg_replace('/\s+/', ' ', $product->get_name()));
    if (mb_strlen($name) > $budget) {
        $name = preg_replace('/\s+\S*$/', '', mb_substr($name, 0, $budget));
        $name = rtrim($name, " -|,.");
    }
    return $name . $suffix;
}

/**
 * H1 server-side cho SPA shell (2026-11-23).
 *
 * index.php render <div id="root"> rỗng (React mount mới có nội dung), nên HTML
 * thô không có <h1> — audit 23/11: 100/103 URL thiếu h1. In h1 vào TRONG #root;
 * createRoot() xoá sạch con của #root khi mount nên không bị trùng h1.
 * Crawler không chạy JS vẫn thấy h1; crawler chạy JS thấy h1 của React.
 */
function oscar_seo_ssr_h1(): void
{
    if (is_admin()) {
        return;
    }
    $h1 = '';
    $product = oscar_seo_resolve_product();
    if ($product) {
        $h1 = $product->get_name();
    } elseif (is_front_page()) {
        $h1 = 'Laptop cũ, phụ kiện và sửa chữa laptop tại Thủ Đức';
    }
    if ($h1 === '') {
        return;
    }
    echo '<h1 class="sr-only">' . esc_html($h1) . '</h1>' . "\n";
}

/**
 * Override og:image for product pages via output buffer.
 */
add_action('wp_head', 'oscar_seo_og_image_ob_start', 0);
function oscar_seo_og_image_ob_start() {
    if (is_admin()) return;
    ob_start();
}
add_action('wp_head', 'oscar_seo_og_image_ob_end', PHP_INT_MAX);
function oscar_seo_og_image_ob_end() {
    if (is_admin()) return;
    $html = ob_get_clean();
    $product = oscar_seo_resolve_product();
    if ($product) {
        $image_id = $product->get_image_id();
        $image_url = $image_id ? wp_get_attachment_image_url($image_id, 'full') : null;
        if ($image_url) {
            $html = preg_replace('/<meta[^>]+property=["\']og:image["\'][^>]*>\s*\n?/i', '', $html);
            $html .= '<meta property="og:image" content="' . esc_url($image_url) . '" />' . "\n";
            $html .= '<meta property="og:image:alt" content="' . esc_attr($product->get_name()) . '" />' . "\n";
        }
    }
    echo $html;
}

/**
 * Remove client-side injected #product-ld (avoids duplicate Product schema).
 */
add_action('wp_footer', 'oscar_seo_remove_client_ld', 99);
function oscar_seo_remove_client_ld() {
    if (is_admin()) return;
    $product = oscar_seo_resolve_product();
    if (!$product) return;
    echo '<script>(function(){var r=function(){var e=document.getElementById("product-ld");if(e)e.remove();};if(document.readyState==="complete"||document.readyState==="interactive"){setTimeout(r,0);}else{document.addEventListener("DOMContentLoaded",r);}})();</script>' . "\n";
}

/**
 * Image sitemap — register /image-sitemap.xml rewrite endpoint.
 * Outputs Google image-sitemap format with proper xmlns:image namespace.
 */
add_action('init', 'oscar_seo_image_sitemap_rewrite');
function oscar_seo_image_sitemap_rewrite() {
    add_rewrite_rule('^image-sitemap\.xml$', 'index.php?oscar_image_sitemap=1', 'top');
}
add_filter('query_vars', 'oscar_seo_image_sitemap_query_var');
function oscar_seo_image_sitemap_query_var($vars) {
    $vars[] = 'oscar_image_sitemap';
    return $vars;
}
add_action('template_redirect', 'oscar_seo_image_sitemap_output', 0);
function oscar_seo_image_sitemap_output() {
    if ((int) get_query_var('oscar_image_sitemap') !== 1) return;

    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

    $per_page = 1000;
    $page     = max(1, (int) ($_GET['page'] ?? 1));
    $offset   = ($page - 1) * $per_page;

    // Collect unique attachment IDs from _thumbnail_id + _product_image_gallery — only PUBLISHED products.
    global $wpdb;
    $values = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key IN ('_thumbnail_id', '_product_image_gallery')
               AND pm.meta_value <> ''
               AND p.post_type = 'product'
               AND p.post_status = 'publish'
             LIMIT %d OFFSET %d",
            $per_page, $offset
        )
    );

    $ids = [];
    foreach ($values as $v) {
        foreach (explode(',', (string) $v) as $piece) {
            $id = (int) trim($piece);
            if ($id > 0) $ids[$id] = true;
        }
    }
    $ids = array_keys($ids);

    foreach ($ids as $att_id) {
        $url = wp_get_attachment_url($att_id);
        if (!$url) continue;
        // Find parent product for title — only published
        $title = '';
        $parent = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT pm.post_id FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key IN ('_thumbnail_id', '_product_image_gallery')
               AND FIND_IN_SET(%d, pm.meta_value) > 0
               AND p.post_type = 'product' AND p.post_status = 'publish'
             LIMIT 1",
            $att_id
        ));
        if ($parent) {
            $title = get_the_title($parent);
        }
        echo '  <url>' . "\n";
        echo '    <loc>' . esc_url($url) . '</loc>' . "\n";
        if ($title) {
            echo '    <image:image>' . "\n";
            echo '      <image:loc>' . esc_url($url) . '</image:loc>' . "\n";
            echo '      <image:title>' . esc_xml($title) . '</image:title>' . "\n";
            echo '    </image:image>' . "\n";
        }
        echo '  </url>' . "\n";
    }

    echo '</urlset>' . "\n";
    exit;
}

/**
 * Yoast XML sitemap URL filter — rewrite product URLs to canonical /san-pham/<slug>-pNNN/.
 *
 * Boss 2026-09-07: Yoast default emits get_permalink() = /product/<slug>/ in
 * product-sitemap.xml, but the canonical URL is /san-pham/<slug>-pNNN/. Google
 * sees /product/ URLs in sitemap → follows 301 → /san-pham/, but also sees
 * /san-pham/ canonical pointing to /product/ → loop → skips indexing both.
 *
 * Fix: rewrite product URLs in Yoast XML sitemap to match the canonical pattern.
 */
add_filter('wpseo_xml_sitemap_post_url', 'oscar_seo_sitemap_product_url', 10, 2);
function oscar_seo_sitemap_product_url($url, $post) {
    if (!$post || !isset($post->post_type) || $post->post_type !== 'product') {
        return $url;
    }
    $source_id = (int) get_post_meta($post->ID, '_oscar_source_id', true);
    if ($source_id <= 0) {
        // Boss 2026-10-27 (GSC audit): product KHÔNG có _oscar_source_id (vd
        // post_id=854 "Chuột không dây BT5.4") → không có URL /san-pham/<slug>-pN/
        // hợp lệ. Yoast mặc định emit get_permalink() = /product/<slug>/ — URL này
        // 302 về trang chủ (không match whitelist) → Google crawl URL rác, mất
        // crawl budget + loãng tín hiệu. Loại post này khỏi sitemap qua filter
        // 'wpseo_exclude_from_sitemap_by_post_ids' (bên dưới) — không trả loc
        // rỗng vì Yoast không validate loc rỗng.
        return $url;
    }
    $slug = (string) get_post_field('post_name', $post->ID);
    if ($slug === '') {
        return $url;
    }
    return home_url('/san-pham/' . $slug . '-p' . $source_id . '/');
}

/**
 * Boss 2026-10-27 (GSC audit): loại product thiếu _oscar_source_id khỏi sitemap.
 * URL /product/<slug>/ của các product này 302 về trang chủ → URL rác trong
 * sitemap làm Google crawl vô ích. Dùng hook exclude chính thức của Yoast.
 */
add_filter('wpseo_exclude_from_sitemap_by_post_ids', 'oscar_seo_sitemap_exclude_orphan_products', 10, 1);
function oscar_seo_sitemap_exclude_orphan_products($excluded_post_ids)
{
    if (!is_array($excluded_post_ids)) {
        return $excluded_post_ids;
    }
    $orphan_ids = get_posts([
        'post_type'      => 'product',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'no_found_rows'  => true,
        'meta_query'     => [
            [
                'key'     => '_oscar_source_id',
                'compare' => 'NOT EXISTS',
            ],
        ],
    ]);
    return array_values(array_unique(array_merge($excluded_post_ids, $orphan_ids)));
}

/**
 * Boss 2026-10-27 (GSC audit): /shop/ (post type archive của 'product') không
 * tồn tại thật — rewrite rule map về index.php?post_type=product, WP không có
 * page shop (wc_get_page_id('shop')=6 nhưng post 6 không tồn tại) → site trả
 * 302 về trang chủ. Sitemap vẫn emit /shop/ → Google crawl URL không có nội
 * dung. Loại archive này khỏi sitemap (post type 'product' dùng /san-pham/).
 */
add_filter('wpseo_sitemap_post_type_archive_link', 'oscar_seo_sitemap_product_archive', 10, 2);
function oscar_seo_sitemap_product_archive($archive_url, $post_type)
{
    if ($post_type === 'product') {
        return false;
    }
    return $archive_url;
}

/**
 * Boss 2026-11-09 (GSC: "Trang có lệnh chuyển hướng"): các page/post còn nằm
 * trong Yoast sitemap nhưng SPA không có route → oscar_whitelist_redirect trả
 * 410. Bỏ khỏi sitemap để Google thôi phát hiện lại.
 */
add_filter('wpseo_exclude_from_sitemap_by_post_ids', 'oscar_seo_sitemap_exclude_dead_pages', 11, 1);
function oscar_seo_sitemap_exclude_dead_pages($excluded_post_ids)
{
    if (!is_array($excluded_post_ids)) {
        $excluded_post_ids = [];
    }
    $dead = [];
    foreach (['sample-page', 'shop', 'cart', 'checkout', 'my-account'] as $slug) {
        $page = get_page_by_path($slug);
        if ($page instanceof WP_Post) {
            $dead[] = (int) $page->ID;
        }
    }
    $hello = get_page_by_path('hello-world', OBJECT, 'post');
    if ($hello instanceof WP_Post) {
        $dead[] = (int) $hello->ID;
    }
    return array_values(array_unique(array_merge($excluded_post_ids, $dead)));
}
