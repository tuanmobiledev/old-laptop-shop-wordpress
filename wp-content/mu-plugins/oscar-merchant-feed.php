<?php
/**
 * Plugin Name: OSCAR Merchant Feed
 * Description: XML feed cho Google Merchant Center tại /merchant-feed.xml (miễn phí, GMC tự fetch hằng ngày).
 * Author: OSCAR Thủ Đức
 *
 * Boss 2026-11-23: kênh Google Shopping. Feed đọc trực tiếp WooCommerce mỗi lần
 * GMC gọi, nên giá/tồn luôn khớp sync Nhanh, không cần sinh file tĩnh.
 */

defined('ABSPATH') || exit;

add_action('template_redirect', 'oscar_merchant_feed_output', 0);
function oscar_merchant_feed_output(): void
{
    $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
    if ($path !== '/merchant-feed.xml') {
        return;
    }
    if (!function_exists('wc_get_products')) {
        status_header(503);
        exit;
    }

    nocache_headers();
    header('Content-Type: application/xml; charset=UTF-8');
    status_header(200);

    $shop_name = get_bloginfo('name');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
    echo '<channel>' . "\n";
    echo '  <title>' . esc_xml($shop_name) . '</title>' . "\n";
    echo '  <link>' . esc_url(home_url('/')) . '</link>' . "\n";
    echo '  <description>' . esc_xml('Sản phẩm laptop và phụ kiện tại ' . $shop_name) . '</description>' . "\n";

    $products = wc_get_products([
        'status'  => 'publish',
        'limit'   => -1,
        'orderby' => 'ID',
        'order'   => 'ASC',
    ]);

    foreach ($products as $product) {
        if (!$product instanceof WC_Product) {
            continue;
        }
        $image = wp_get_attachment_image_url($product->get_image_id(), 'full');
        $price = (float) $product->get_price();
        $link  = oscar_merchant_feed_link($product);
        // Bỏ SP thiếu dữ liệu bắt buộc — GMC sẽ từ chối cả item chứ không chỉ cảnh báo.
        if (!$image || $price <= 0 || $link === '') {
            continue;
        }

        $name = trim(preg_replace('/\s+/', ' ', $product->get_name()));
        $description = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(
            $product->get_short_description() ?: $product->get_description()
        )));
        if ($description === '') {
            $description = $name;
        }
        $brand = (string) ($product->get_meta('_oscar_brand') ?: $product->get_attribute('pa_brand'));
        $is_new = has_term('laptop-moi', 'product_cat', $product->get_id());
        $is_accessory = has_term('phu-kien', 'product_cat', $product->get_id());
        // Boss 2026-11-23: chỉ đẩy SP còn tồn trên Nhanh. SP hết hàng làm GMC
        // tốn lượt duyệt mà không hiển thị, nên bỏ hẳn khỏi feed.
        if ($product->get_stock_status() !== 'instock') {
            continue;
        }
        $in_stock = true;

        echo "  <item>\n";
        echo '    <g:id>oscar-' . (int) $product->get_id() . "</g:id>\n";
        echo '    <g:title>' . esc_xml(mb_substr($name, 0, 150)) . "</g:title>\n";
        echo '    <g:description>' . esc_xml(mb_substr($description, 0, 5000)) . "</g:description>\n";
        echo '    <g:link>' . esc_url($link) . "</g:link>\n";
        echo '    <g:image_link>' . esc_url($image) . "</g:image_link>\n";
        echo '    <g:availability>' . ($in_stock ? 'in_stock' : 'out_of_stock') . "</g:availability>\n";
        // GMC: g:price là giá gốc, g:sale_price là giá đang bán và phải thấp hơn.
        // Trước đây cả hai cùng bằng giá bán → GMC từ chối item (2026-11-26).
        $regular = (float) $product->get_regular_price();
        echo '    <g:price>' . (int) round($regular > $price ? $regular : $price) . " VND</g:price>\n";
        if ($regular > $price) {
            echo '    <g:sale_price>' . (int) round($price) . " VND</g:sale_price>\n";
        }
        echo '    <g:condition>' . ($is_new ? 'new' : 'used') . "</g:condition>\n";
        // Hàng cũ không có GTIN → khai báo để GMC không báo lỗi "missing GTIN".
        echo "    <g:identifier_exists>no</g:identifier_exists>\n";
        if ($brand !== '') {
            echo '    <g:brand>' . esc_xml($brand) . "</g:brand>\n";
        }
        echo '    <g:google_product_category>' . esc_xml($is_accessory
            ? 'Electronics > Electronics Accessories'
            : 'Electronics > Computers > Laptops') . "</g:google_product_category>\n";
        echo "    <g:shipping>\n";
        echo "      <g:country>VN</g:country>\n";
        echo "      <g:service>Giao hàng</g:service>\n";
        echo "      <g:price>0 VND</g:price>\n";
        echo "    </g:shipping>\n";
        echo "  </item>\n";
    }

    echo '</channel>' . "\n";
    echo '</rss>' . "\n";
    exit;
}

/**
 * Link canonical: /san-pham/<slug>-p<oscar_source_id>/ (giống canonical + sitemap).
 * SP thủ công không có source id thì dùng permalink mặc định.
 */
function oscar_merchant_feed_link(WC_Product $product): string
{
    $source_id = (int) get_post_meta($product->get_id(), '_oscar_source_id', true);
    $slug      = (string) get_post_field('post_name', $product->get_id());
    if ($source_id > 0 && $slug !== '') {
        return home_url('/san-pham/' . $slug . '-p' . $source_id . '/');
    }
    return (string) get_permalink($product->get_id());
}
