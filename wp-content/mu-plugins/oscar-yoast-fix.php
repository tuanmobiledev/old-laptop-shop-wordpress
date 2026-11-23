<?php
/**
 * Plugin Name: Oscar Yoast SEO Fix
 * Description: Fill gaps in Yoast-generated titles/descriptions on maytinhthuduc.com.
 *              - Taxonomy archives: remove "Archives" suffix + descriptive meta description
 *              - /blog/ list page: proper title + description
 *              - PDP fallback: when Yoast returns generic brand, use REQUEST_URI slug
 *              - XML sitemap: drop taxonomy archives + author archive that 302 to `/`
 *
 * Author: Oscar Dev
 * Version: 1.3.0
 */
defined('ABSPATH') || exit;

/**
 * Fix taxonomy archive title: remove "Archives" suffix.
 * e.g. "Laptop cũ Archives - Laptop OSCAR" → "Laptop cũ - Laptop OSCAR"
 */
add_filter('wpseo_title', static function ($title) {
    if (is_admin()) return $title;
    if (is_tax() || is_category() || is_tag()) {
        $title = preg_replace('/\s+Archives\s+/i', ' ', $title);
        $title = preg_replace('/^Page\s+\d+\s+of\s+\d+\s+/i', '', $title);
    }
    return $title;
}, 20);

/**
 * Fix taxonomy archive description: use term description if available,
 * else generate from term title + count.
 */
add_filter('wpseo_metadesc', static function ($desc) {
    if (is_admin()) return $desc;
    if (is_tax() || is_category() || is_tag()) {
        $term = get_queried_object();
        if (!$term || empty($term->name)) return $desc;
        $term_desc = trim(term_description($term));
        if (!empty($term_desc)) {
            $desc = wp_strip_all_tags(strip_shortcodes($term_desc));
            $desc = mb_substr($desc, 0, 160);
        } elseif (empty($desc) || strlen($desc) < 30) {
            $count = isset($term->count) ? (int) $term->count : 0;
            $desc = sprintf(
                '%s (%d sản phẩm) tại %s. Hàng chính hãng, bảo hành uy tín, tư vấn miễn phí.',
                $term->name, $count, get_bloginfo('name')
            );
        }
    }
    return $desc;
}, 20);

/**
 * Fix /blog/ list page (WP page ID 922) — Yoast falls back to brand for both title+desc.
 */
add_filter('wpseo_title', static function ($title) {
    if (is_admin()) return $title;
    if (is_page() && (int) get_queried_object_id() === 922) {
        return 'Blog chia sẻ kiến thức laptop | Laptop OSCAR Thủ Đức';
    }
    return $title;
}, 21);

add_filter('wpseo_metadesc', static function ($desc) {
    if (is_admin()) return $desc;
    if (is_page() && (int) get_queried_object_id() === 922) {
        return 'Blog chia sẻ kiến thức, đánh giá laptop cũ, hướng dẫn kỹ thuật và mẹo hay tại Laptop OSCAR Thủ Đức.';
    }
    return $desc;
}, 21);

/**
 * PDP title: tên sản phẩm trong Nhanh dài 91-160 ký tự (audit 2026-11-23), Google
 * cắt mất phần sau. Rút về ≤65 ký tự, cắt theo ranh giới từ, giữ hãng + model + specs.
 */
add_filter('wpseo_title', static function ($title) {
    if (is_admin()) {
        return $title;
    }
    // PDP render qua index.php?oscar_product_id=… nên is_singular('product') có thể
    // false; nhận diện bằng URL /san-pham/<slug>-p<id>/.
    $uri = isset($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : '';
    $post = null;
    if (preg_match('#/san-pham/[a-z0-9-]+?-p(\d+)/?$#i', $uri, $m)) {
        $post = get_post((int) $m[1]);
    } elseif (is_singular('product')) {
        $post = get_queried_object();
    }
    if (!$post instanceof WP_Post) {
        return $title;
    }
    $suffix = ' - Laptop OSCAR';
    $budget = 65 - mb_strlen($suffix);
    $name = trim(preg_replace('/\s+/', ' ', $post->post_title));
    if (mb_strlen($name) <= $budget) {
        return $name . $suffix;
    }
    $cut = mb_substr($name, 0, $budget);
    $cut = preg_replace('/\s+\S*$/', '', $cut); // bỏ từ bị cắt giữa chừng
    return rtrim($cut, " -|,.") . $suffix;
}, 23);

/**
 * Rút tên sản phẩm về ≤50 ký tự (cắt theo ranh giới từ) + hậu tố thương hiệu.
 */
function oscar_yf_short_product_title(): string
{
    $uri = isset($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : '';
    if (!preg_match('#/san-pham/[a-z0-9-]+?-p(\d+)/?$#i', $uri, $m)) {
        return '';
    }
    // p<ID> trong URL là ID sản phẩm bên Nhanh, KHÔNG phải WP post ID — phải
    // resolve qua oscar_seo_resolve_product() (oscar-seo.php) mới ra đúng máy.
    $name = '';
    if (function_exists('oscar_seo_resolve_product')) {
        $product = oscar_seo_resolve_product();
        if ($product) {
            $name = $product->get_name();
        }
    }
    if ($name === '') {
        $post = get_post((int) $m[1]);
        $name = $post instanceof WP_Post ? $post->post_title : '';
    }
    if ($name === '') {
        return '';
    }
    $suffix = ' - Laptop OSCAR';
    $budget = 65 - mb_strlen($suffix);
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if (mb_strlen($name) <= $budget) {
        return $name . $suffix;
    }
    $cut = mb_substr($name, 0, $budget);
    $cut = preg_replace('/\s+\S*$/', '', $cut);
    return rtrim($cut, " -|,.") . $suffix;
}

// Yoast in <title> bằng đường riêng cho PDP (query var oscar_product_id), filter
// wpseo_title không bắt được → chặn ở pre_get_document_title với priority cuối.
add_filter('pre_get_document_title', static function ($title) {
    if (is_admin()) {
        return $title;
    }
    $short = oscar_yf_short_product_title();
    return $short !== '' ? $short : $title;
}, 99);

/**
 * Trang chủ + bài viết: title Yoast ghép vượt 65 ký tự (audit 23/11: home 73,
 * 2 bài blog 84 và 79). PDP do filter priority 99 phía trên xử lý, ở đây bỏ qua.
 */
add_filter('pre_get_document_title', static function ($title) {
    if (is_admin()) {
        return $title;
    }
    if (is_front_page() || is_home()) {
        return 'Laptop cũ & sửa chữa laptop Thủ Đức – Laptop OSCAR';
    }
    if (is_singular('post')) {
        $suffix = ' | Laptop OSCAR';
        $budget = 65 - mb_strlen($suffix);
        $name   = trim(preg_replace('/\s+/', ' ', get_the_title()));
        if (mb_strlen($name) <= $budget) {
            return $name . $suffix;
        }
        // Ưu tiên cắt ở dấu ngắt cuối cùng (":" "–" "|" "," ".") để không lửng
        // câu kiểu "7 điều nên kiểm"; không có thì cắt ở ranh giới từ.
        $cut  = mb_substr($name, 0, $budget);
        $best = 0;
        foreach ([':', '–', '—', '|', ',', '.'] as $sep) {
            $pos = mb_strrpos($cut, $sep);
            if ($pos !== false && $pos > $best) {
                $best = $pos;
            }
        }
        $cut = $best >= 18
            ? mb_substr($cut, 0, $best)
            : preg_replace('/\s+\S*$/', '', $cut);
        return rtrim($cut, " -|,.:–—") . $suffix;
    }
    return $title;
}, 100);

/**
 * Trang chủ: description lấy tagline (50 ký tự) quá ngắn cho Google (audit 23/11).
 */
add_filter('wpseo_metadesc', static function ($desc) {
    if (is_admin()) {
        return $desc;
    }
    if (is_front_page() || is_home()) {
        return 'Laptop OSCAR Thủ Đức: mua bán laptop cũ, phụ kiện và sửa chữa laptop tại Thủ Đức. Máy kiểm tra kỹ, bảo hành 6–12 tháng, hỗ trợ trả góp.';
    }
    return $desc;
}, 22);

/**
 * PDP fallback: KHÔNG sinh meta description từ slug nữa (2026-11-06).
 *
 * Bug: filter này trả desc kiểu "Hp Envy Laptop 17 Da0013dx Ultra 7 155h ..."
 * (ucwords trên slug) và nó được Yoast in TRƯỚC desc đúng của theme
 * (`oscar_shop_meta()` build từ short_description) ⇒ trang có 2 thẻ
 * <meta name="description">, Google lấy thẻ đầu = chuỗi slug sai hoa/thường.
 * Trả '' để Yoast không in gì, theme là nguồn duy nhất.
 */
add_filter('wpseo_metadesc', static function ($desc) {
    if (is_admin()) return $desc;
    $uri = isset($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : '';
    if (preg_match('#/san-pham/[a-z0-9-]+?-p(\d+)/?$#i', $uri)) {
        return '';
    }
    return $desc;
}, 22);

/**
 * XML sitemap: bỏ taxonomy archive không tồn tại (2026-11-07).
 *
 * Web chạy SPA nên /product-category/* và /blog/category/* đều 302 về `/`.
 * Yoast vẫn liệt kê 6 URL đó trong sitemap ⇒ GSC báo "Trang bị chuyển hướng",
 * sitemap mất tín nhiệm. Chặn tại gốc: is_valid_taxonomy() gate cả index link
 * lẫn entry, nên filter này xoá luôn 2 sub-sitemap.
 */
add_filter('wpseo_sitemap_exclude_taxonomy', static function ($exclude, $taxonomy) {
    return in_array($taxonomy, ['product_cat', 'category'], true) ? true : $exclude;
}, 10, 2);

/**
 * XML sitemap: bỏ author archive (2026-11-07).
 * /blog/author/admin/ 302 về `/` → cùng bệnh với taxonomy ở trên. Site chỉ có
 * 1 tác giả và không có trang tác giả thật, nên loại luôn khỏi sitemap.
 */
add_filter('wpseo_sitemap_exclude_author', '__return_empty_array');
