<?php
/**
 * Plugin Name: OSCAR Blog Permalinks
 * Description: Ép cấu trúc permalink bài viết về /blog/%postname%/. DB dựng lại
 *              (2026-11-07) để permalink_structure = /%postname%/, nên bài viết
 *              nằm ở gốc và bị oscar-whitelist-redirect trả 410. Toàn bộ code
 *              khác (whitelist, html sitemap) đều giả định /blog/<slug>/.
 * Version: 1.0.0
 * Author: Laptop OSCAR Thủ Đức
 */

defined('ABSPATH') || exit;

add_action('init', function () {
    if (get_option('oscar_blog_permalinks_applied_v2') === '1') {
        return;
    }
    if (get_option('permalink_structure') !== '/blog/%postname%/') {
        update_option('permalink_structure', '/blog/%postname%/');
    }
    // flush_rewrite_rules() không đủ: option rewrite_rules cũ vẫn được dùng lại
    // nên /blog/<slug>/ vẫn 404. Xoá để WP sinh lại từ permalink_structure mới.
    delete_option('rewrite_rules');
    update_option('oscar_blog_permalinks_applied_v2', '1', false);
}, 1);
