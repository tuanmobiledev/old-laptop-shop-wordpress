<?php
/**
 * Plugin Name: OSCAR Blog Categories
 * Description: Tạo lại 6 category blog cố định nếu bị thiếu. Endpoint
 *              /wp-json/oscar/v1/blog/create từ chối category không tồn tại,
 *              nên sau lần dựng lại DB (2026-11-07) blog không đăng được bài nào.
 * Version: 1.0.0
 * Author: Laptop OSCAR Thủ Đức
 */

defined('ABSPATH') || exit;

add_action('init', function () {
    if (get_option('oscar_blog_categories_seeded') === '6') {
        return;
    }
    // slug => tên hiển thị, giữ đúng danh sách oscar-blog-auto-poster chấp nhận.
    $categories = [
        'danh-gia-san-pham' => 'Đánh giá sản phẩm',
        'tu-van-chon-mua'   => 'Tư vấn chọn mua',
        'kien-thuc-laptop'  => 'Kiến thức laptop',
        'su-dung-bao-duong' => 'Sử dụng & bảo dưỡng',
        'so-sanh'           => 'So sánh',
        'tin-cong-nghe'     => 'Tin công nghệ',
    ];
    $created = 0;
    foreach ($categories as $slug => $name) {
        if (get_term_by('slug', $slug, 'category')) {
            $created++;
            continue;
        }
        $term = wp_insert_term($name, 'category', ['slug' => $slug]);
        if (!is_wp_error($term)) {
            $created++;
        }
    }
    if ($created === count($categories)) {
        update_option('oscar_blog_categories_seeded', (string) $created, false);
    }
}, 11);
