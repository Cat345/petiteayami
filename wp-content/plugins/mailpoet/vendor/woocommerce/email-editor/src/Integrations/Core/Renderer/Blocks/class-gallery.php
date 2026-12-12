<?php
declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks;
if (!defined('ABSPATH')) exit;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Table_Wrapper_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Dom_Document_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Html_Processing_Helper;
class Gallery extends Abstract_Block_Renderer {
protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
$columns = $this->get_columns_from_attributes( $parsed_block['attrs'] ?? array() );
$layout_width = (int) Styles_Helper::parse_value( $rendering_context->get_layout_width_without_padding() );
$gallery_rows = $this->extract_gallery_rows( $parsed_block, $columns, $layout_width );
if ( empty( $gallery_rows ) ) {
return '';
}
return $this->build_email_layout( $gallery_rows, $columns, $parsed_block, $block_content, $rendering_context );
}
private function extract_gallery_rows( array $parsed_block, int $columns, int $layout_width ): array {
$gallery_attrs = $parsed_block['attrs'] ?? array();
$gallery_aspect_ratio = $gallery_attrs['aspectRatio'] ?? null;
$auto_crop = $columns > 1 && false !== ( $gallery_attrs['imageCrop'] ?? true ) && in_array( $gallery_aspect_ratio, array( null, '', 'auto' ), true );
$images = array();
$attachment_ids = array();
foreach ( $parsed_block['innerBlocks'] ?? array() as $block ) {
if ( 'core/image' !== ( $block['blockName'] ?? null ) || ! isset( $block['innerHTML'] ) ) {
continue;
}
$image_html = $this->extract_image_from_html( $block['innerHTML'] );
if ( '' === $image_html ) {
continue;
}
$image_attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
$image_ratio = $image_attrs['aspectRatio'] ?? null;
if ( ! is_string( $image_ratio ) || null === Html_Processing_Helper::parse_aspect_ratio( $image_ratio ) ) {
$image_ratio = null;
}
$images[] = array(
'html' => $image_html,
'attrs' => $image_attrs,
'ratio' => $image_ratio,
);
if ( $auto_crop && null === $image_ratio && is_numeric( $image_attrs['id'] ?? null ) && (int) $image_attrs['id'] > 0 ) {
$attachment_ids[ count( $images ) - 1 ] = (int) $image_attrs['id'];
}
}
if ( 1 === count( $images ) % $columns ) {
unset( $attachment_ids[ count( $images ) - 1 ] );
}
if ( ! empty( $attachment_ids ) ) {
_prime_post_caches( array_unique( $attachment_ids ), false );
}
$gallery_ratio = is_string( $gallery_aspect_ratio ) ? $gallery_aspect_ratio : null;
$gallery_rows = array();
foreach ( array_chunk( $images, $columns ) as $row ) {
$cell_width = max( 1, intdiv( $layout_width, count( $row ) ) );
$row_ratio = $auto_crop && count( $row ) > 1 ? $this->get_auto_crop_ratio( $row ) : $gallery_ratio;
$row_html = array();
foreach ( $row as $image ) {
$image_html = $this->apply_aspect_ratio_crop( $image['html'], $image['ratio'] ?? $row_ratio, $cell_width, $image['attrs'] );
$row_html[] = $this->normalize_image_for_email( $image_html, $cell_width );
}
$gallery_rows[] = $row_html;
}
return $gallery_rows;
}
private function get_auto_crop_ratio( array $row ): ?string {
$ratios = array();
foreach ( $row as $image ) {
$html = new \WP_HTML_Tag_Processor( $image['html'] );
if ( ! $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
continue;
}
if ( null !== $image['ratio'] ) {
$ratio = Html_Processing_Helper::parse_aspect_ratio( $image['ratio'] );
if ( null !== $ratio && $ratio > 0 && is_finite( $ratio ) ) {
$ratios[ $image['ratio'] ] = $ratio;
}
continue;
}
$size = $this->get_gallery_image_size( $image['attrs'], $html );
if ( null === $size ) {
return null;
}
list( $width, $height ) = $size;
$ratios[ "$width/$height" ] = $width / $height;
}
if ( count( $ratios ) < 2 || max( $ratios ) <= min( $ratios ) * 1.01 ) {
return null;
}
return (string) array_search( min( $ratios ), $ratios, true );
}
private function get_gallery_image_size( array $attrs, \WP_HTML_Tag_Processor $html ): ?array {
$src = $html->get_attribute( 'src' );
if ( is_string( $src ) && isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) && (int) $attrs['id'] > 0 ) {
$slug = isset( $attrs['sizeSlug'] ) && is_string( $attrs['sizeSlug'] ) ? $attrs['sizeSlug'] : 'full';
$size = $this->get_attachment_size_for_src( (int) $attrs['id'], $slug, $src );
if ( null !== $size ) {
return $size;
}
}
$width = $this->get_positive_dimension( $html->get_attribute( 'width' ) );
$height = $this->get_positive_dimension( $html->get_attribute( 'height' ) );
return $width > 0 && $height > 0 ? array( $width, $height ) : null;
}
private function get_attachment_size_for_src( int $id, string $slug, string $src ): ?array {
$metadata = wp_get_attachment_metadata( $id, true );
$sizes = $metadata['sizes'] ?? array();
$stored = is_array( $sizes ) ? ( $sizes[ $slug ] ?? array() ) : null;
$malformed_size = ! is_array( $stored );
$stored = $malformed_size ? array() : $stored;
$full_width = $this->get_positive_dimension( $metadata['width'] ?? null );
$full_height = $this->get_positive_dimension( $metadata['height'] ?? null );
$stored_width = $this->get_positive_dimension( $stored['width'] ?? null );
$stored_height = $this->get_positive_dimension( $stored['height'] ?? null );
$stored_file = $stored['file'] ?? null;
$has_full_size = $full_width > 0 && $full_height > 0;
$has_stored_size = is_string( $stored_file ) && '' !== $stored_file && $stored_width > 0 && $stored_height > 0;
if ( ! $has_full_size && ! $has_stored_size ) {
return null;
}
$saved_url = $this->get_file_url_for_src( $src );
if ( null !== $saved_url ) {
$original = wp_get_attachment_url( $id );
if ( is_string( $original ) ) {
if ( $has_stored_size && path_join( dirname( $original ), $stored_file ) === $saved_url ) {
return array( $stored_width, $stored_height );
}
if ( $has_full_size && $original === $saved_url ) {
return array( $full_width, $full_height );
}
}
}
$size = false;
if ( $has_full_size && ! $malformed_size && ( null === $stored_file || is_string( $stored_file ) ) ) {
if ( $has_stored_size || empty( $stored ) ) {
$size = wp_get_attachment_image_src( $id, $slug );
} elseif ( wp_attachment_is_image( $id ) ) {
$size = apply_filters( 'image_downsize', false, $id, $slug );
}
}
if ( is_array( $size ) && ( $size[0] ?? null ) === $src ) {
$width = $this->get_positive_dimension( $size[1] ?? null );
$height = $this->get_positive_dimension( $size[2] ?? null );
return $width > 0 && $height > 0 ? array( $width, $height ) : null;
}
return null;
}
private function get_file_url_for_src( string $src ): ?string {
$parts = explode( '?', $src, 2 );
$file = $parts[0];
$query = $parts[1] ?? null;
if ( '' === $file || false !== strpos( $src, '#' ) ) {
return null;
}
if ( null === $query ) {
return $file;
}
if ( 0 !== strpos( $query, 'w=' ) ) {
return null;
}
$width = substr( $query, 2 );
return ctype_digit( $width ) && '0' !== $width[0] ? $file : null;
}
private function get_positive_dimension( $value ): int {
if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
return max( 0, (int) $value );
}
return 0;
}
private function extract_image_from_html( string $html_content ): string {
$result = '';
if ( preg_match( '/<a[^>]*href=(["\'])(.*?)\1[^>]*>(\s*<img[^>]*>)\s*<\/a>/s', $html_content, $link_matches ) ) {
$sanitized_url = esc_url( $link_matches[2] );
$sanitized_img = Html_Processing_Helper::sanitize_image_html( $link_matches[3] );
if ( '' !== $sanitized_img ) {
if ( ! empty( $sanitized_url ) ) {
$result .= '<a href="' . $sanitized_url . '">' . $sanitized_img . '</a>';
} else {
$result .= $sanitized_img;
}
}
} elseif ( preg_match( '/<img[^>]*>/', $html_content, $img_matches ) ) {
$result = Html_Processing_Helper::sanitize_image_html( $img_matches[0] );
}
if ( preg_match( '/(<figcaption[^>]*>)(.*?)(<\/figcaption>)/s', $html_content, $caption_matches ) ) {
if ( Html_Processing_Helper::validate_container_attributes( $caption_matches[1] . $caption_matches[3] ) ) {
$sanitized_caption = Html_Processing_Helper::sanitize_caption_html( $caption_matches[2] );
$result .= '<br><div class="wp-element-caption" style="font-size: 13px; line-height: 1.0;">' . $sanitized_caption . '</div>';
}
} elseif ( preg_match( '/(<span class="wp-element-caption"[^>]*>)(.*?)(<\/span>)/s', $html_content, $caption_matches ) ) {
if ( Html_Processing_Helper::validate_container_attributes( $caption_matches[1] . $caption_matches[3] ) ) {
$sanitized_caption = Html_Processing_Helper::sanitize_caption_html( $caption_matches[2] );
$result .= '<br><div class="wp-element-caption" style="font-size: 13px; line-height: 1.0;">' . $sanitized_caption . '</div>';
}
}
return $result;
}
private function normalize_image_for_email( string $img_html, int $cell_width ): string {
if ( '' === $img_html ) {
return $img_html;
}
$html = new \WP_HTML_Tag_Processor( $img_html );
if ( ! $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
return $img_html;
}
$html->remove_attribute( 'class' );
if ( $cell_width > 0 ) {
$raw_width = $html->get_attribute( 'width' );
$width = is_string( $raw_width ) && is_numeric( $raw_width ) ? (int) $raw_width : 0;
if ( $width > $cell_width ) {
$raw_height = $html->get_attribute( 'height' );
$height = is_string( $raw_height ) && is_numeric( $raw_height ) ? (int) $raw_height : 0;
if ( $height > 0 ) {
$scaled_height = max( 1, (int) round( $height * ( $cell_width / $width ) ) );
$html->set_attribute( 'height', esc_attr( (string) $scaled_height ) );
}
$html->set_attribute( 'width', esc_attr( (string) $cell_width ) );
}
}
return $html->get_updated_html();
}
private function apply_aspect_ratio_crop( string $img_html, ?string $aspect_ratio, int $cell_width = 0, array $image_attrs = array() ): string {
if ( null === $aspect_ratio || '' === $img_html ) {
return $img_html;
}
$aspect_ratio = trim( $aspect_ratio );
$ratio_value = Html_Processing_Helper::parse_aspect_ratio( $aspect_ratio );
if ( null === $ratio_value ) {
return $img_html;
}
$html = new \WP_HTML_Tag_Processor( $img_html );
if ( ! $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
return $img_html;
}
$width = $cell_width > 0 ? $cell_width : 0;
$height = Html_Processing_Helper::get_crop_height( $width, $ratio_value );
$src_attribute = $html->get_attribute( 'src' );
$image_url = is_string( $src_attribute ) ? $src_attribute : '';
$filtered_url = apply_filters( 'woocommerce_email_editor_gallery_cropped_image_url', $image_url, $aspect_ratio, $width, $height, $image_attrs );
$cropped_url = Html_Processing_Helper::get_server_cropped_url( $filtered_url, $image_url );
if ( '' !== $cropped_url ) {
$html->set_attribute( 'src', $cropped_url );
if ( $width > 0 && $height > 0 ) {
$html->set_attribute( 'width', esc_attr( (string) $width ) );
$html->set_attribute( 'height', esc_attr( (string) $height ) );
}
$crop_styles = sprintf( 'aspect-ratio: %s; object-fit: cover; width: 100%%; height: auto; max-width: 100%%; display: block;', $aspect_ratio );
} else {
$crop_styles = sprintf( 'aspect-ratio: %s; object-fit: cover; width: 100%%; height: auto; display: block;', $aspect_ratio );
}
$existing_style = $html->get_attribute( 'style' ) ?? '';
$existing_style = '' !== $existing_style ? ( rtrim( $existing_style, ';' ) . '; ' ) : '';
$html->set_attribute( 'style', esc_attr( $existing_style . $crop_styles ) );
return $html->get_updated_html();
}
private function extract_gallery_caption( string $block_content ): string {
if ( preg_match( '/(<figcaption class="blocks-gallery-caption[^"]*"[^>]*>)(.*?)(<\/figcaption>)/s', $block_content, $matches ) ) {
if ( Html_Processing_Helper::validate_container_attributes( $matches[1] . $matches[3] ) ) {
return Html_Processing_Helper::sanitize_caption_html( trim( $matches[2] ) );
}
}
return '';
}
private function build_email_layout( array $gallery_rows, int $columns, array $parsed_block, string $block_content, Rendering_Context $rendering_context ): string {
$original_wrapper_classname = ( new Dom_Document_Helper( $block_content ) )->get_attribute_value_by_tag_name( 'figure', 'class' ) ?? '';
$block_attrs = $parsed_block['attrs'] ?? array();
$gallery_caption = $this->extract_gallery_caption( $block_content );
$block_styles = Styles_Helper::get_block_styles( $block_attrs, $rendering_context, array( 'padding', 'border', 'background', 'background-color', 'color' ) );
$block_styles = Styles_Helper::extend_block_styles(
$block_styles,
array(
'width' => '100%',
'border-collapse' => 'collapse',
'text-align' => $rendering_context->get_default_text_align(),
)
);
$table_attrs = array(
'class' => 'email-block-gallery ' . Html_Processing_Helper::clean_css_classes( $original_wrapper_classname ),
'style' => $block_styles['css'],
'width' => '100%',
);
$cell_attrs = array();
if ( isset( $parsed_block['email_attrs']['width'] ) ) {
$cell_attrs['width'] = $parsed_block['email_attrs']['width'];
}
$gallery_content = '';
foreach ( $gallery_rows as $row_images ) {
$gallery_content .= $this->build_gallery_row_table( $row_images, $columns, 8 );
}
if ( ! empty( $gallery_caption ) ) {
$gallery_content .= '<br><div class="blocks-gallery-caption wp-element-caption" style="font-size: 13px; line-height: 1.0; text-align: center;">' . $gallery_caption . '</div>';
}
return Table_Wrapper_Helper::render_table_wrapper( $gallery_content, $table_attrs, $cell_attrs );
}
private function build_gallery_row_table( array $row_images, int $total_columns, int $cell_padding ): string {
$images_in_row = count( $row_images );
$row_cells = '';
if ( 1 === $images_in_row ) {
$cell_attrs = array(
'style' => sprintf( 'width: %s; padding: %dpx; vertical-align: top; text-align: center;', Html_Processing_Helper::sanitize_css_value( '100%' ), $cell_padding ),
'valign' => 'top',
'colspan' => $total_columns,
);
$row_cells .= Table_Wrapper_Helper::render_table_cell( $row_images[0], $cell_attrs );
} else {
$cell_width_percent = 100 / $images_in_row;
foreach ( $row_images as $image_html ) {
$cell_attrs = array(
'style' => sprintf(
'width: %s; padding: %dpx; vertical-align: top; text-align: center;',
Html_Processing_Helper::sanitize_css_value( sprintf( '%.2f%%', $cell_width_percent ) ),
$cell_padding
),
'valign' => 'top',
);
$row_cells .= Table_Wrapper_Helper::render_table_cell( $image_html, $cell_attrs );
}
}
return sprintf(
'<table role="presentation" style="width: %s; border-collapse: collapse; table-layout: fixed;"><tr>%s</tr></table>',
Html_Processing_Helper::sanitize_css_value( '100%' ),
$row_cells
);
}
private function get_columns_from_attributes( array $block_attrs ): int {
$columns = $block_attrs['columns'] ?? 3;
$columns = max( 1, min( 8, (int) $columns ) );
return $columns;
}
}
