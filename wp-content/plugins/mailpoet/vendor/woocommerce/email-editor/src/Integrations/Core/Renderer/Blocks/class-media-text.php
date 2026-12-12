<?php
declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks;
if (!defined('ABSPATH')) exit;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preset_Variable_Resolver;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Html_Processing_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Table_Wrapper_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Dom_Document_Helper;
class Media_Text extends Abstract_Block_Renderer {
private const MEDIA_CELL_PADDING = 10;
protected function render_content( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
$block_attrs = $parsed_block['attrs'] ?? array();
$inner_blocks = $parsed_block['innerBlocks'] ?? array();
$media_content = $this->extract_media_from_html( $parsed_block['innerHTML'] ?? $block_content );
$text_content = '';
foreach ( $inner_blocks as $block ) {
$text_content .= render_block( $block );
}
if ( empty( $media_content ) || empty( $text_content ) ) {
return '';
}
$media_content = $this->fit_media_image_to_cell( $media_content, $parsed_block, $rendering_context );
return $this->build_email_layout( $media_content, $text_content, $block_attrs, $block_content, $rendering_context );
}
private function extract_media_from_html( string $block_content ): string {
$media_content = '';
if ( preg_match( '/<figure[^>]*class="[^"]*\bwp-block-media-text__media\b[^"]*"[^>]*>(.*?)<\/figure>/s', $block_content, $matches ) ) {
$media_content = trim( $matches[1] );
}
return $media_content;
}
private function build_email_layout( string $media_content, string $text_content, array $block_attrs, string $block_content, Rendering_Context $rendering_context ): string {
$original_wrapper_classname = ( new Dom_Document_Helper( $block_content ) )->get_attribute_value_by_tag_name( 'div', 'class' ) ?? '';
$media_position = $block_attrs['mediaPosition'] ?? $rendering_context->get_start_side();
$vertical_alignment = $this->get_vertical_alignment_from_attributes( $block_attrs );
$media_width = $this->get_media_width_from_attributes( $block_attrs );
$text_width = 100 - $media_width;
if ( ! empty( $block_attrs['href'] ) ) {
$media_content = $this->wrap_media_with_link( $media_content, $block_attrs['href'] );
}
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
'class' => 'email-block-media-text ' . $original_wrapper_classname,
'style' => $block_styles['css'],
'width' => '100%',
);
$media_cell_attrs = array(
'style' => sprintf( 'width: %d%%; padding: %dpx; vertical-align: %s;', $media_width, self::MEDIA_CELL_PADDING, $vertical_alignment ),
'valign' => $vertical_alignment,
);
$text_cell_attrs = array(
'style' => sprintf( 'width: %d%%; padding: 0 8%%; vertical-align: %s;', $text_width, $vertical_alignment ),
'valign' => $vertical_alignment,
);
$media_cell = Table_Wrapper_Helper::render_table_cell( $media_content, $media_cell_attrs );
$text_cell = Table_Wrapper_Helper::render_table_cell( $text_content, $text_cell_attrs );
if ( 'right' === $media_position ) {
$cells = $text_cell . $media_cell;
} else {
$cells = $media_cell . $text_cell;
}
return Table_Wrapper_Helper::render_table_wrapper( $cells, $table_attrs, array(), array(), false );
}
private function fit_media_image_to_cell( string $media_content, array $parsed_block, Rendering_Context $rendering_context ): string {
if ( ! isset( $parsed_block['email_attrs']['width'] ) ) {
return $media_content;
}
$block_attrs = $parsed_block['attrs'] ?? array();
$email_width = Styles_Helper::parse_value( $parsed_block['email_attrs']['width'] );
$block_width = $email_width - $this->get_horizontal_box_width( $block_attrs, $email_width, $rendering_context );
$cell_width = (int) floor( $block_width * $this->get_media_width_from_attributes( $block_attrs ) / 100 );
$max_width = $cell_width - 2 * self::MEDIA_CELL_PADDING;
if ( $max_width <= 0 ) {
$max_width = max( 1, $cell_width );
}
$html = new \WP_HTML_Tag_Processor( $media_content );
if ( ! $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
return $media_content;
}
$saved_width = $html->get_attribute( 'width' );
$saved_height = $html->get_attribute( 'height' );
if ( is_numeric( $saved_width ) && (float) $saved_width > 0 && is_numeric( $saved_height ) ) {
Html_Processing_Helper::scale_height_attribute( $html, $max_width );
} else {
$html->remove_attribute( 'height' );
}
$html->set_attribute( 'width', (string) $max_width );
$style = $html->get_attribute( 'style' );
$style = is_string( $style ) ? rtrim( trim( $style ), ';' ) . ';' : '';
$html->set_attribute( 'style', $style . sprintf( 'max-width:%dpx;width:100%%;height:auto;', $max_width ) );
return $html->get_updated_html();
}
private function get_horizontal_box_width( array $block_attrs, float $email_width, Rendering_Context $rendering_context ): float {
$padding = $block_attrs['style']['spacing']['padding'] ?? array();
$border = $block_attrs['style']['border'] ?? array();
$padding = is_array( $padding ) ? $padding : array();
$border = is_array( $border ) ? $border : array();
$values = array( $padding['left'] ?? '0px', $padding['right'] ?? '0px' );
foreach ( array( 'left', 'right' ) as $side ) {
$side_border = is_array( $border[ $side ] ?? null ) ? $border[ $side ] : array();
$values[] = $side_border['width'] ?? $border['width'] ?? '0px';
}
$variables_map = null;
$total = 0.0;
foreach ( $values as $value ) {
if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
continue;
}
$value = (string) $value;
if ( Preset_Variable_Resolver::is_preset_reference( $value ) ) {
$variables_map = $variables_map ?? Preset_Variable_Resolver::get_variables_map( $rendering_context->get_theme_json() );
$value = Preset_Variable_Resolver::resolve( $value, $variables_map );
}
if ( '%' === substr( trim( $value ), -1 ) ) {
$total += $email_width * Styles_Helper::parse_value( $value ) / 100;
continue;
}
$px = Styles_Helper::convert_to_px( $value, false );
$total += Styles_Helper::parse_value( $px ?? $value );
}
return $total;
}
private function get_vertical_alignment_from_attributes( array $block_attrs ): string {
$vertical_alignment = $block_attrs['verticalAlignment'] ?? 'middle';
switch ( $vertical_alignment ) {
case 'top':
return 'top';
case 'center':
return 'middle';
case 'bottom':
return 'bottom';
default:
return 'middle';
}
}
private function get_media_width_from_attributes( array $block_attrs ): int {
$media_width = $block_attrs['mediaWidth'] ?? 50;
$media_width = max( 1, min( 99, (int) $media_width ) );
return $media_width;
}
private function wrap_media_with_link( string $media_content, string $href ): string {
if ( false !== strpos( $media_content, '<a ' ) ) {
return $media_content;
}
return '<a href="' . esc_url( $href ) . '">' . $media_content . '</a>';
}
}
