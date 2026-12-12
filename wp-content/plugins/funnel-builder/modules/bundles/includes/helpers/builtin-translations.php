<?php
/**
 * Built-in words for the store's language, for shopper text the store has no translation of.
 *
 * @package WFFN_Bundles
 */

namespace WFFN\Bundles\Includes\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translations kept in code, by language and by English source string. They answer this
 * plugin's own gettext calls (`register()`), so any string in the table follows the store's
 * language wherever it is printed. They are used only when the store has no translation of
 * the string, so a language pack or Loco Translate always wins.
 */
class Builtin_Translations {

	/**
	 * The text domain these words answer for.
	 */
	const DOMAIN = 'funnel-builder';

	/**
	 * Parsed plural rules by expression.
	 *
	 * @var array<string,\Plural_Forms|false>
	 */
	private static $rules = array();

	/**
	 * Each locale's entry once built, so a cart loop does not rebuild the table and re-run
	 * its filter on every lookup.
	 *
	 * @var array<string,array>
	 */
	private static $entries = array();

	/**
	 * The contexts the module gave strings Funnel Builder also uses plain ("Offer", "Add %s").
	 *
	 * @var string[]
	 */
	const OWN_CONTEXTS = array( 'bundle offer line', 'bundle item checkbox' );

	/**
	 * The request's locale once init has run; null until then.
	 *
	 * @var string|null
	 */
	private static $locale = null;

	/**
	 * Answer this plugin's gettext calls from the table: `__()`, `_x()` and `_n()` and their
	 * escaping forms.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'gettext_' . self::DOMAIN, array( __CLASS__, 'on_gettext' ), 10, 2 );
		add_filter( 'gettext_with_context_' . self::DOMAIN, array( __CLASS__, 'on_gettext_with_context' ), 10, 3 );
		add_filter( 'ngettext_' . self::DOMAIN, array( __CLASS__, 'on_ngettext' ), 10, 4 );
		add_action( 'change_locale', array( __CLASS__, 'forget_locale' ) );
	}

	/**
	 * `gettext_{domain}`: the built-in words for a string the store has no translation of.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        English source.
	 * @return string
	 */
	public static function on_gettext( $translation, $text ) {
		return self::answer( $translation, $text, '' );
	}

	/**
	 * `gettext_with_context_{domain}`: as `on_gettext()`, an entry keyed "context\4text" first.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        English source.
	 * @param string $context     Context.
	 * @return string
	 */
	public static function on_gettext_with_context( $translation, $text, $context ) {
		return self::answer( $translation, $text, (string) $context );
	}

	/**
	 * `ngettext_{domain}`: the built-in form for the count.
	 *
	 * @param string $translation Translated text.
	 * @param string $single      English singular source.
	 * @param string $plural      English plural source.
	 * @param int    $count       The count.
	 * @return string
	 */
	public static function on_ngettext( $translation, $single, $plural, $count ) {
		if ( ( $translation !== $single && $translation !== $plural ) || ! did_action( 'init' ) ) {
			return $translation;
		}
		$form = self::form( $single, (int) $count );

		return '' === $form || self::has_own_plural( $single, $plural ) ? $translation : $form;
	}

	/**
	 * The built-in words for an untranslated string, or the gettext result as it came.
	 *
	 * Before init the words are not asked for: an add-on may not have added its own yet,
	 * and nothing a shopper sees is printed that early.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        English source.
	 * @param string $context     Context, '' for none.
	 * @return string
	 */
	private static function answer( $translation, $text, $context ) {
		if ( $translation !== $text || ! did_action( 'init' ) ) {
			return $translation;
		}
		// A context-keyed entry answers only calls with that context: "Offer" and "Add %s"
		// are Funnel Builder's own strings too, in the same domain, and theirs stay its own.
		$words = '' === $context ? '' : self::text( $context . "\4" . $text );
		$words = '' === $words ? self::text( $text ) : $words;
		if ( '' === $words && in_array( $context, self::OWN_CONTEXTS, true ) && ! self::has_own( $text, $context ) ) {
			// No built-in word: a pack's plain translation of the same English answers the
			// module's own context call it has no entry for yet (Funnel Builder's ru_RU
			// "Offer"). Only these contexts: Funnel Builder's own _x() calls keep theirs.
			$plain = self::own_plain( $text );
			if ( '' !== $plain ) {
				return $plain;
			}
		}

		return '' === $words || self::has_own( $text, $context ) ? $translation : $words;
	}

	/**
	 * The loaded translation file's answer for a string without context, '' when it has none.
	 *
	 * Read from the file itself, not through gettext, so no filter answers in its place.
	 *
	 * @param string $text English source.
	 * @return string
	 */
	private static function own_plain( $text ) {
		if ( ! self::has_own( $text, '' ) ) {
			return '';
		}
		if ( class_exists( 'WP_Translation_Controller' ) ) {
			$own = \WP_Translation_Controller::get_instance()->translate( $text, '', self::DOMAIN );

			return false === $own ? '' : (string) $own;
		}

		return (string) get_translations_for_domain( self::DOMAIN )->translate( $text );
	}

	/**
	 * Whether the loaded translation file has this string, even one translated as the
	 * English itself (a German pack that keeps "Bundle"): that is a translator's choice.
	 *
	 * @param string $text    English source.
	 * @param string $context Context, '' for none.
	 * @return bool
	 */
	private static function has_own( $text, $context ) {
		if ( ! is_textdomain_loaded( self::DOMAIN ) ) {
			return false;
		}
		if ( class_exists( 'WP_Translation_Controller' ) ) {
			return false !== \WP_Translation_Controller::get_instance()->translate( $text, $context, self::DOMAIN );
		}
		$own = get_translations_for_domain( self::DOMAIN );
		$key = '' === $context ? $text : $context . "\4" . $text;

		return isset( $own->entries[ $key ] );
	}

	/**
	 * Whether the loaded translation file has this counted string, even with forms kept
	 * in English.
	 *
	 * WordPress 6.5+ keeps a plural entry apart from the singular one, so
	 * `has_own()` does not see it.
	 *
	 * @param string $single English singular source.
	 * @param string $plural English plural source.
	 * @return bool
	 */
	private static function has_own_plural( $single, $plural ) {
		if ( ! is_textdomain_loaded( self::DOMAIN ) ) {
			return false;
		}
		if ( class_exists( 'WP_Translation_Controller' ) ) {
			return false !== \WP_Translation_Controller::get_instance()->translate_plural( array( $single, $plural ), 1, '', self::DOMAIN );
		}
		$own = get_translations_for_domain( self::DOMAIN );

		return isset( $own->entries[ $single ] );
	}

	/**
	 * The words for a counted string in the store's language, '' when there are none.
	 *
	 * @param string $source The English singular source, as `_n()` gets it (e.g. 'Hide %d item').
	 * @param int    $count  The count; `%d` in the words stands for it.
	 * @return string
	 */
	public static function plural( $source, $count ) {
		$form = self::form( $source, $count );

		return '' === $form || false === strpos( $form, '%d' ) ? $form : sprintf( $form, (int) $count );
	}

	/**
	 * A `_n()` result, or the built-in form for the count when it came back untranslated.
	 *
	 * The result is still a format: placeholders are left for the caller to fill.
	 *
	 * @param string $translated The `_n()` result.
	 * @param string $single     The English singular source.
	 * @param string $plural     The English plural source.
	 * @param int    $count      The count.
	 * @return string
	 */
	public static function fallback_n( $translated, $single, $plural, $count ) {
		if ( ( $translated !== $single && $translated !== $plural ) || self::has_own_plural( $single, $plural ) ) {
			return $translated;
		}
		$form = self::form( $single, $count );

		return '' !== $form ? $form : $translated;
	}

	/**
	 * The built-in form a count takes, unformatted, '' when there is none.
	 *
	 * @param string $source The English singular source.
	 * @param int    $count  The count.
	 * @return string
	 */
	private static function form( $source, $count ) {
		$entry = self::entry();
		$forms = isset( $entry[ $source ] ) ? array_values( (array) $entry[ $source ] ) : array();
		if ( empty( $forms ) ) {
			return '';
		}
		$index = min( self::plural_index( $entry, (int) $count, self::language() ), count( $forms ) - 1 );

		return (string) $forms[ max( 0, $index ) ];
	}

	/**
	 * The words for a plain string in the store's language, '' when there are none.
	 *
	 * @param string $source The English source string.
	 * @return string
	 */
	public static function text( $source ) {
		$entry = self::entry();
		$value = $entry[ $source ] ?? '';

		return (string) ( is_array( $value ) ? reset( $value ) : $value );
	}

	/**
	 * A gettext result, or the built-in words when it came back untranslated.
	 *
	 * @param string $translated The gettext result.
	 * @param string $original   The English source string.
	 * @return string
	 */
	public static function fallback( $translated, $original ) {
		if ( $translated !== $original || self::has_own( $original, '' ) ) {
			return $translated;
		}
		$text = self::text( $original );

		return '' !== $text ? $text : $translated;
	}

	/**
	 * The store language's entry: full locale first ('de_CH'), then the language ('de').
	 *
	 * @return array
	 */
	private static function entry() {
		$locale = self::locale();
		if ( isset( self::$entries[ $locale ] ) ) {
			return self::$entries[ $locale ];
		}
		$lang  = self::language();
		$all   = self::all();
		$entry = $all[ $locale ] ?? ( $all[ $lang ] ?? array() );
		$entry = is_array( $entry ) ? $entry : array();
		// Kept only once init has run: before it, an add-on may not have added its words yet.
		if ( did_action( 'init' ) ) {
			self::$entries[ $locale ] = $entry;
		}

		return $entry;
	}

	/**
	 * The request's locale, read once after init.
	 *
	 * The filters run on every untranslated Funnel Builder string, and determine_locale()
	 * walks its filters and the user's setting each time. switch_to_locale() clears it.
	 *
	 * @return string
	 */
	private static function locale() {
		if ( null !== self::$locale ) {
			return self::$locale;
		}
		$locale = (string) determine_locale();
		if ( did_action( 'init' ) ) {
			self::$locale = $locale;
		}

		return $locale;
	}

	/**
	 * Forget the cached locale when switch_to_locale() or restore_previous_locale() runs.
	 *
	 * @return void
	 */
	public static function forget_locale() {
		self::$locale = null;
	}

	/**
	 * The store's language code ('de' for de_CH).
	 *
	 * @return string
	 */
	private static function language() {
		return strtolower( (string) strtok( self::locale(), '_' ) );
	}

	/**
	 * Every language's words.
	 *
	 * @return array
	 */
	private static function all() {
		$two   = 'nplurals=2; plural=(n != 1);';
		$above = 'nplurals=2; plural=(n > 1);';
		$all   = array(
			'ja' => array(
				'plural-forms'                         => 'nplurals=1; plural=0;',
				'Hide %d item'                         => array( '%d個の項目を非表示' ),
				'Show %d item'                         => array( '%d個の項目を表示' ),
				'This item:'                           => 'この商品:',
				'This item: %s'                        => 'この商品: %s',
				'Total:'                               => '合計:',
				'You save %s'                          => '%sお得',
				'Frequently bought together'           => 'よく一緒に購入されている商品',
				'Already in your cart'                 => 'すでにカートに入っています',
				'Add %d item to cart'                  => array( '%d個の商品をカートに追加' ),
				'Add %1$d more item to save %2$s'      => array( 'あと%1$d個追加で%2$sお得' ),
				'Add %1$d item to save %2$s'           => array( '%1$d個追加で%2$sお得' ),
				'Choose at least one item.'            => '商品を1つ以上選択してください。',
				'Choose this product’s options first.' => 'まずこの商品のオプションを選択してください。',
				'Choose options for %s first.'         => 'まず%sのオプションを選択してください。',
				'Multi-product offer'                  => '複数商品セット',
				'Complete the pack'                    => 'セットで揃える',
				'Buy 1'                                => '1個購入',
				'This bundle is currently out of stock.' => 'このセットは現在在庫切れです。',
				'This bundle can’t be added right now. Unavailable: %s.' => 'このセットは現在追加できません。在庫なし: %s。',
				'+%d more'                             => array( '他%d件' ),
				"bundle offer line\4Offer"           => '特典',
				'%s - Bundle'                          => '%s - セット',
				'Bundle'                               => 'セット',
				'Fixed Bundle'                         => '固定セット',
				'Frequently Bought Together'           => 'よく一緒に購入されている商品',
				'Select options first'                 => 'まずオプションを選択してください',
				'Show all %d options'                  => 'すべてのオプション（%d件）を表示',
				'Show fewer options'                   => '表示するオプションを減らす',
				'Done'                                 => '完了',
				'Bundle added to your cart.'           => 'セットをカートに追加しました。',
				'This bundle is no longer available. Please refresh the page and try again.' => 'このセットは現在ご利用いただけません。ページを再読み込みして、もう一度お試しください。',
				'That option is no longer available. Please choose another and try again.' => 'そのオプションは現在ご利用いただけません。別のオプションを選んで、もう一度お試しください。',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => '選択した商品の一部を追加できません。選択内容を確認して、もう一度お試しください。',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'このセットの商品の一部が在庫切れのため、現在セットを追加できません。',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => '在庫が不足しているため、このセットを追加できません。数量を減らして、もう一度お試しください。',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => '選択内容がこのセットの条件を満たしていません。数量を調整して、もう一度お試しください。',
				'Please add items to your bundle before adding to cart.' => 'カートに追加する前に、セットに商品を追加してください。',
				'Your selection is too large. Please reduce the number of items and try again.' => '選択した商品が多すぎます。商品の数を減らして、もう一度お試しください。',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'カートに接続できませんでした。ページを再読み込みして、もう一度お試しください。',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'このページが長時間開かれていたため、セッションの有効期限が切れました。ページを再読み込みして、もう一度お試しください。',
				'We couldn’t add this bundle to your cart. Please try again.' => 'このセットをカートに追加できませんでした。もう一度お試しください。',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => '申し訳ありません。このセットをカートに追加できませんでした。もう一度お試しください。',
				"bundle item checkbox\4Add %s"         => '%sを追加',
				'The bundle sets this price.'          => 'この価格はセットで決まります。',
				'The bundle sets the quantity.'        => '数量はセットで決まります。',
				'An item in this bundle is out of stock, so it can’t be added.' => 'このセットの商品が在庫切れのため、追加できません。',
				'%s - Change'                          => '%s - 変更',
				'Complete your selection above to add it to your order.' => '注文に追加するには、上で選択を完了してください。',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'このセットはカートに%1$d個までです：「%2$s」は1回の注文あたりの数量が制限されています。',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '「%s」はその価格では購入できなくなったため、カートから削除されました。' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%sは、含まれる商品が購入できなくなったため、カートから削除されました。' ),
				'Your bundle'                          => 'あなたのセット',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'この商品はセットでのみ購入できるため、カートに追加されませんでした。',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '「%s」は1回の注文につき1つまでのため、このセットを追加できません。',
				'“%s” is out of stock, so this bundle can’t be added.' => '「%s」が在庫切れのため、このセットを追加できません。',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'このセットに必要な「%s」の在庫が不足しています。数量を減らして、もう一度お試しください。',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( '「%2$s」の残りは%1$d個で、すでに%3$d個がカートにあるため、このセットの%4$d個は追加できません。数量を減らしてください。' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( '「%2$s」の残りは%1$d個ですが、このセットには%3$d個必要です。数量を減らしてください。' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => '「%s」がないため、そのセットの残りの商品は割引対象外になりました。もう一度追加すると割引が適用されます。',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '「%s」はセット割引の対象外になったため、通常価格になりました。' ),
				'Limit one per order'                  => '1回の注文につき1点まで',
				'Insufficient stock'                   => '在庫不足',
				'(only %s left in stock)'              => '（在庫残り%s点）',
				'Bundle price'                         => 'セット価格',
			),
			'es' => array(
				'plural-forms'                         => $two,
				'Hide %d item'                         => array( 'Ocultar %d artículo', 'Ocultar %d artículos' ),
				'Show %d item'                         => array( 'Mostrar %d artículo', 'Mostrar %d artículos' ),
				'This item:'                           => 'Este artículo:',
				'This item: %s'                        => 'Este artículo: %s',
				'Total:'                               => 'Total:',
				'You save %s'                          => 'Ahorras %s',
				'Frequently bought together'           => 'Comprados juntos habitualmente',
				'Already in your cart'                 => 'Ya está en tu carrito',
				'Add %d item to cart'                  => array( 'Añadir %d artículo al carrito', 'Añadir %d artículos al carrito' ),
				'Add %1$d more item to save %2$s'      => array( 'Añade %1$d artículo más para ahorrar %2$s', 'Añade %1$d artículos más para ahorrar %2$s' ),
				'Add %1$d item to save %2$s'           => array( 'Añade %1$d artículo para ahorrar %2$s', 'Añade %1$d artículos para ahorrar %2$s' ),
				'Choose at least one item.'            => 'Elige al menos un artículo.',
				'Choose this product’s options first.' => 'Primero elige las opciones de este producto.',
				'Choose options for %s first.'         => 'Primero elige las opciones de %s.',
				'Multi-product offer'                  => 'Oferta multiproducto',
				'Complete the pack'                    => 'Completa el pack',
				'Buy 1'                                => 'Compra 1',
				'This bundle is currently out of stock.' => 'Este pack está agotado en este momento.',
				'This bundle can’t be added right now. Unavailable: %s.' => 'Este pack no se puede añadir ahora. No disponible: %s.',
				'+%d more'                             => array( '+%d más', '+%d más' ),
				"bundle offer line\4Offer"           => 'Oferta',
				'%s - Bundle'                          => '%s - Pack',
				'Bundle'                               => 'Pack',
				'Fixed Bundle'                         => 'Pack fijo',
				'Frequently Bought Together'           => 'Comprados juntos habitualmente',
				'Select options first'                 => 'Selecciona primero las opciones',
				'Show all %d options'                  => 'Ver las %d opciones',
				'Show fewer options'                   => 'Ver menos opciones',
				'Done'                                 => 'Listo',
				'Bundle added to your cart.'           => 'Pack añadido a tu carrito.',
				'This bundle is no longer available. Please refresh the page and try again.' => 'Este pack ya no está disponible. Actualiza la página e inténtalo de nuevo.',
				'That option is no longer available. Please choose another and try again.' => 'Esa opción ya no está disponible. Elige otra e inténtalo de nuevo.',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => 'Algunos artículos de tu selección no se pueden añadir. Revisa tu selección e inténtalo de nuevo.',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'Uno o más artículos de este pack están agotados, así que no se puede añadir ahora.',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => 'No hay suficientes existencias para añadir este pack. Reduce la cantidad e inténtalo de nuevo.',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => 'Tu selección no cumple los requisitos de este pack. Ajusta la cantidad e inténtalo de nuevo.',
				'Please add items to your bundle before adding to cart.' => 'Añade artículos a tu pack antes de añadirlo al carrito.',
				'Your selection is too large. Please reduce the number of items and try again.' => 'Tu selección es demasiado grande. Reduce el número de artículos e inténtalo de nuevo.',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'No hemos podido acceder a tu carrito. Actualiza la página e inténtalo de nuevo.',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'Esta página lleva un tiempo abierta y tu sesión ha caducado. Actualiza la página e inténtalo de nuevo.',
				'We couldn’t add this bundle to your cart. Please try again.' => 'No hemos podido añadir este pack a tu carrito. Inténtalo de nuevo.',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => 'Lo sentimos, no se ha podido añadir este pack a tu carrito. Inténtalo de nuevo.',
				"bundle item checkbox\4Add %s"         => 'Añadir %s',
				'The bundle sets this price.'          => 'El precio lo fija el pack.',
				'The bundle sets the quantity.'        => 'La cantidad la fija el pack.',
				'An item in this bundle is out of stock, so it can’t be added.' => 'Un artículo de este pack está agotado, así que no se puede añadir.',
				'%s - Change'                          => '%s - Cambiar',
				'Complete your selection above to add it to your order.' => 'Completa tu selección arriba para añadirlo a tu pedido.',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'Solo puedes tener %1$d de este pack en tu carrito: «%2$s» está limitado por pedido.',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '«%s» ya no está disponible a ese precio y se ha eliminado de tu carrito.', '«%s» ya no están disponibles a ese precio y se han eliminado de tu carrito.' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%s se ha eliminado de tu carrito porque uno de sus productos ya no está disponible.', '%s se han eliminado de tu carrito porque un producto de cada uno ya no está disponible.' ),
				'Your bundle'                          => 'Tu pack',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'Ese artículo solo se puede comprar como parte de un pack, así que no se ha añadido a tu carrito.',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '«%s» solo se puede comprar una vez por pedido, así que no se puede añadir este pack.',
				'“%s” is out of stock, so this bundle can’t be added.' => '«%s» está agotado, así que no se puede añadir este pack.',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'No hay suficientes existencias de «%s» para este pack. Reduce la cantidad e inténtalo de nuevo.',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( 'Solo queda %1$d de «%2$s» y ya hay %3$d en tu carrito, así que no caben los %4$d de este pack. Reduce la cantidad.', 'Solo quedan %1$d de «%2$s» y ya hay %3$d en tu carrito, así que no caben los %4$d de este pack. Reduce la cantidad.' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( 'Solo queda %1$d de «%2$s», pero este pack necesita %3$d. Reduce la cantidad.', 'Solo quedan %1$d de «%2$s», pero este pack necesita %3$d. Reduce la cantidad.' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => 'Sin «%s», el resto de ese pack ya no tiene descuento. Vuelve a añadirlo para ahorrar de nuevo.',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '«%s» ya no tiene el descuento de su pack, así que ahora tiene su precio normal.', '«%s» ya no tienen el descuento de su pack, así que ahora tienen su precio normal.' ),
				'Limit one per order'                  => 'Límite de uno por pedido',
				'Insufficient stock'                   => 'Existencias insuficientes',
				'(only %s left in stock)'              => '(solo quedan %s en stock)',
				'Bundle price'                         => 'Precio del pack',
			),
			'de' => array(
				'plural-forms'                         => $two,
				'Hide %d item'                         => array( '%d Produkt ausblenden', '%d Produkte ausblenden' ),
				'Show %d item'                         => array( '%d Produkt anzeigen', '%d Produkte anzeigen' ),
				'This item:'                           => 'Dieser Artikel:',
				'This item: %s'                        => 'Dieser Artikel: %s',
				'Total:'                               => 'Gesamt:',
				'You save %s'                          => 'Du sparst %s',
				'Frequently bought together'           => 'Wird oft zusammen gekauft',
				'Already in your cart'                 => 'Bereits im Warenkorb',
				'Add %d item to cart'                  => array( '%d Artikel in den Warenkorb legen', '%d Artikel in den Warenkorb legen' ),
				'Add %1$d more item to save %2$s'      => array( 'Füge %1$d weiteren Artikel hinzu und spare %2$s', 'Füge %1$d weitere Artikel hinzu und spare %2$s' ),
				'Add %1$d item to save %2$s'           => array( 'Füge %1$d Artikel hinzu und spare %2$s', 'Füge %1$d Artikel hinzu und spare %2$s' ),
				'Choose at least one item.'            => 'Wähle mindestens einen Artikel aus.',
				'Choose this product’s options first.' => 'Wähle zuerst die Optionen dieses Produkts.',
				'Choose options for %s first.'         => 'Wähle zuerst die Optionen für %s.',
				'Multi-product offer'                  => 'Kombi-Angebot',
				'Complete the pack'                    => 'Vervollständige das Set',
				'Buy 1'                                => '1 kaufen',
				'This bundle is currently out of stock.' => 'Dieses Set ist derzeit nicht vorrätig.',
				'This bundle can’t be added right now. Unavailable: %s.' => 'Dieses Set kann gerade nicht hinzugefügt werden. Nicht verfügbar: %s.',
				'+%d more'                             => array( '+%d weiterer', '+%d weitere' ),
				"bundle offer line\4Offer"           => 'Angebot',
				'%s - Bundle'                          => '%s - Set',
				'Bundle'                               => 'Set',
				'Fixed Bundle'                         => 'Festes Set',
				'Frequently Bought Together'           => 'Wird oft zusammen gekauft',
				'Select options first'                 => 'Bitte zuerst Optionen wählen',
				'Show all %d options'                  => 'Alle %d Optionen anzeigen',
				'Show fewer options'                   => 'Weniger Optionen anzeigen',
				'Done'                                 => 'Fertig',
				'Bundle added to your cart.'           => 'Set wurde in deinen Warenkorb gelegt.',
				'This bundle is no longer available. Please refresh the page and try again.' => 'Dieses Set ist nicht mehr verfügbar. Bitte lade die Seite neu und versuche es noch einmal.',
				'That option is no longer available. Please choose another and try again.' => 'Diese Option ist nicht mehr verfügbar. Bitte wähle eine andere und versuche es noch einmal.',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => 'Einige Artikel deiner Auswahl können nicht hinzugefügt werden. Bitte prüfe deine Auswahl und versuche es noch einmal.',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'Mindestens ein Artikel dieses Sets ist nicht vorrätig, daher kann das Set gerade nicht hinzugefügt werden.',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => 'Der Bestand reicht für dieses Set nicht aus. Bitte verringere die Menge und versuche es noch einmal.',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => 'Deine Auswahl erfüllt die Bedingungen dieses Sets nicht. Bitte passe die Menge an und versuche es noch einmal.',
				'Please add items to your bundle before adding to cart.' => 'Bitte füge deinem Set Artikel hinzu, bevor du es in den Warenkorb legst.',
				'Your selection is too large. Please reduce the number of items and try again.' => 'Deine Auswahl ist zu groß. Bitte verringere die Anzahl der Artikel und versuche es noch einmal.',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'Wir konnten deinen Warenkorb nicht erreichen. Bitte lade die Seite neu und versuche es noch einmal.',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'Diese Seite war länger geöffnet, daher ist deine Sitzung abgelaufen. Bitte lade die Seite neu und versuche es noch einmal.',
				'We couldn’t add this bundle to your cart. Please try again.' => 'Wir konnten dieses Set nicht in deinen Warenkorb legen. Bitte versuche es noch einmal.',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => 'Leider konnte dieses Set nicht in deinen Warenkorb gelegt werden. Bitte versuche es noch einmal.',
				"bundle item checkbox\4Add %s"         => '%s hinzufügen',
				'The bundle sets this price.'          => 'Den Preis legt das Set fest.',
				'The bundle sets the quantity.'        => 'Die Menge legt das Set fest.',
				'An item in this bundle is out of stock, so it can’t be added.' => 'Ein Artikel dieses Sets ist nicht vorrätig, daher kann es nicht hinzugefügt werden.',
				'%s - Change'                          => '%s - Ändern',
				'Complete your selection above to add it to your order.' => 'Schließe oben deine Auswahl ab, um es deiner Bestellung hinzuzufügen.',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'Du kannst nur %1$d dieses Sets im Warenkorb haben: „%2$s“ ist pro Bestellung begrenzt.',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '„%s“ ist zu diesem Preis nicht mehr erhältlich und wurde aus deinem Warenkorb entfernt.', '„%s“ sind zu diesem Preis nicht mehr erhältlich und wurden aus deinem Warenkorb entfernt.' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%s wurde aus deinem Warenkorb entfernt, weil ein enthaltenes Produkt nicht mehr verfügbar ist.', '%s wurden aus deinem Warenkorb entfernt, weil jeweils ein enthaltenes Produkt nicht mehr verfügbar ist.' ),
				'Your bundle'                          => 'Dein Set',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'Dieser Artikel ist nur als Teil eines Sets erhältlich und wurde daher nicht in deinen Warenkorb gelegt.',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '„%s“ kann nur einmal pro Bestellung gekauft werden, daher kann dieses Set nicht hinzugefügt werden.',
				'“%s” is out of stock, so this bundle can’t be added.' => '„%s“ ist nicht vorrätig, daher kann dieses Set nicht hinzugefügt werden.',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'Von „%s“ ist für dieses Set nicht genug vorrätig. Bitte verringere die Menge und versuche es noch einmal.',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( 'Von „%2$s“ ist nur noch %1$d übrig und %3$d liegt bereits in deinem Warenkorb, daher passen die %4$d dieses Sets nicht. Bitte verringere die Menge.', 'Von „%2$s“ sind nur noch %1$d übrig und %3$d liegen bereits in deinem Warenkorb, daher passen die %4$d dieses Sets nicht. Bitte verringere die Menge.' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( 'Von „%2$s“ ist nur noch %1$d übrig, dieses Set braucht aber %3$d. Bitte verringere die Menge.', 'Von „%2$s“ sind nur noch %1$d übrig, dieses Set braucht aber %3$d. Bitte verringere die Menge.' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => 'Ohne „%s“ ist der Rest dieses Sets nicht mehr rabattiert. Füge es wieder hinzu, um erneut zu sparen.',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '„%s“ ist nicht mehr als Teil seines Sets rabattiert und kostet jetzt den regulären Preis.', '„%s“ sind nicht mehr als Teil ihres Sets rabattiert und kosten jetzt den regulären Preis.' ),
				'Limit one per order'                  => 'Maximal eins pro Bestellung',
				'Insufficient stock'                   => 'Nicht genug vorrätig',
				'(only %s left in stock)'              => '(nur noch %s auf Lager)',
				'Bundle price'                         => 'Set-Preis',
			),
			'fr' => array(
				'plural-forms'                         => $above,
				'Hide %d item'                         => array( 'Masquer %d article', 'Masquer %d articles' ),
				'Show %d item'                         => array( 'Afficher %d article', 'Afficher %d articles' ),
				'This item:'                           => 'Cet article :',
				'This item: %s'                        => 'Cet article : %s',
				'Total:'                               => 'Total :',
				'You save %s'                          => 'Vous économisez %s',
				'Frequently bought together'           => 'Souvent achetés ensemble',
				'Already in your cart'                 => 'Déjà dans votre panier',
				'Add %d item to cart'                  => array( 'Ajouter %d article au panier', 'Ajouter %d articles au panier' ),
				'Add %1$d more item to save %2$s'      => array( 'Ajoutez encore %1$d article pour économiser %2$s', 'Ajoutez encore %1$d articles pour économiser %2$s' ),
				'Add %1$d item to save %2$s'           => array( 'Ajoutez %1$d article pour économiser %2$s', 'Ajoutez %1$d articles pour économiser %2$s' ),
				'Choose at least one item.'            => 'Choisissez au moins un article.',
				'Choose this product’s options first.' => 'Choisissez d’abord les options de ce produit.',
				'Choose options for %s first.'         => 'Choisissez d’abord les options de %s.',
				'Multi-product offer'                  => 'Offre multi-produits',
				'Complete the pack'                    => 'Complétez le lot',
				'Buy 1'                                => 'Acheter 1',
				'This bundle is currently out of stock.' => 'Ce lot est actuellement en rupture de stock.',
				'This bundle can’t be added right now. Unavailable: %s.' => 'Ce lot ne peut pas être ajouté pour le moment. Indisponible : %s.',
				'+%d more'                             => array( '+%d autre', '+%d autres' ),
				"bundle offer line\4Offer"           => 'Offre',
				'%s - Bundle'                          => '%s - Lot',
				'Bundle'                               => 'Lot',
				'Fixed Bundle'                         => 'Lot fixe',
				'Frequently Bought Together'           => 'Souvent achetés ensemble',
				'Select options first'                 => 'Choisissez d’abord les options',
				'Show all %d options'                  => 'Afficher les %d options',
				'Show fewer options'                   => 'Afficher moins d’options',
				'Done'                                 => 'Terminé',
				'Bundle added to your cart.'           => 'Lot ajouté à votre panier.',
				'This bundle is no longer available. Please refresh the page and try again.' => 'Ce lot n’est plus disponible. Veuillez actualiser la page et réessayer.',
				'That option is no longer available. Please choose another and try again.' => 'Cette option n’est plus disponible. Veuillez en choisir une autre et réessayer.',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => 'Certains articles de votre sélection ne peuvent pas être ajoutés. Veuillez vérifier votre sélection et réessayer.',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'Un ou plusieurs articles de ce lot sont en rupture de stock : le lot ne peut pas être ajouté pour le moment.',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => 'Le stock est insuffisant pour ajouter ce lot. Veuillez réduire la quantité et réessayer.',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => 'Votre sélection ne remplit pas les conditions de ce lot. Veuillez ajuster la quantité et réessayer.',
				'Please add items to your bundle before adding to cart.' => 'Veuillez ajouter des articles à votre lot avant de l’ajouter au panier.',
				'Your selection is too large. Please reduce the number of items and try again.' => 'Votre sélection est trop importante. Veuillez réduire le nombre d’articles et réessayer.',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'Impossible d’accéder à votre panier. Veuillez actualiser la page et réessayer.',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'Cette page est ouverte depuis un moment et votre session a expiré. Veuillez actualiser la page et réessayer.',
				'We couldn’t add this bundle to your cart. Please try again.' => 'Impossible d’ajouter ce lot à votre panier. Veuillez réessayer.',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => 'Désolé, ce lot n’a pas pu être ajouté à votre panier. Veuillez réessayer.',
				"bundle item checkbox\4Add %s"         => 'Ajouter %s',
				'The bundle sets this price.'          => 'Ce prix est fixé par le lot.',
				'The bundle sets the quantity.'        => 'La quantité est fixée par le lot.',
				'An item in this bundle is out of stock, so it can’t be added.' => 'Un article de ce lot est en rupture de stock : il ne peut pas être ajouté.',
				'%s - Change'                          => '%s - Modifier',
				'Complete your selection above to add it to your order.' => 'Complétez votre sélection ci-dessus pour l’ajouter à votre commande.',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'Vous ne pouvez avoir que %1$d exemplaire(s) de ce lot dans votre panier : « %2$s » est limité par commande.',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '« %s » n’est plus disponible à ce prix et a été retiré de votre panier.', '« %s » ne sont plus disponibles à ce prix et ont été retirés de votre panier.' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%s a été retiré de votre panier car un de ses produits n’est plus disponible.', '%s ont été retirés de votre panier car un produit de chacun n’est plus disponible.' ),
				'Your bundle'                          => 'Votre lot',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'Cet article ne peut être acheté que dans un lot : il n’a donc pas été ajouté à votre panier.',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '« %s » ne peut être acheté qu’une fois par commande : ce lot ne peut donc pas être ajouté.',
				'“%s” is out of stock, so this bundle can’t be added.' => '« %s » est en rupture de stock : ce lot ne peut donc pas être ajouté.',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'Le stock de « %s » est insuffisant pour ce lot. Veuillez réduire la quantité et réessayer.',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( 'Il ne reste que %1$d « %2$s » et %3$d est déjà dans votre panier : impossible d’ajouter les %4$d de ce lot. Veuillez réduire la quantité.', 'Il ne reste que %1$d « %2$s » et %3$d sont déjà dans votre panier : impossible d’ajouter les %4$d de ce lot. Veuillez réduire la quantité.' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( 'Il ne reste que %1$d « %2$s », mais ce lot en nécessite %3$d. Veuillez réduire la quantité.', 'Il ne reste que %1$d « %2$s », mais ce lot en nécessite %3$d. Veuillez réduire la quantité.' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => 'Sans « %s », le reste de ce lot n’est plus remisé. Ajoutez-le à nouveau pour profiter de la remise.',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '« %s » ne bénéficie plus de la remise de son lot et revient à son prix normal.', '« %s » ne bénéficient plus de la remise de leur lot et reviennent à leur prix normal.' ),
				'Limit one per order'                  => 'Limité à un par commande',
				'Insufficient stock'                   => 'Stock insuffisant',
				'(only %s left in stock)'              => '(plus que %s en stock)',
				'Bundle price'                         => 'Prix du lot',
			),
			'pt' => array(
				'plural-forms'                         => $above,
				'Hide %d item'                         => array( 'Ocultar %d item', 'Ocultar %d itens' ),
				'Show %d item'                         => array( 'Mostrar %d item', 'Mostrar %d itens' ),
				'This item:'                           => 'Este item:',
				'This item: %s'                        => 'Este item: %s',
				'Total:'                               => 'Total:',
				'You save %s'                          => 'Você economiza %s',
				'Frequently bought together'           => 'Frequentemente comprados juntos',
				'Already in your cart'                 => 'Já está no seu carrinho',
				'Add %d item to cart'                  => array( 'Adicionar %d item ao carrinho', 'Adicionar %d itens ao carrinho' ),
				'Add %1$d more item to save %2$s'      => array( 'Adicione mais %1$d item para economizar %2$s', 'Adicione mais %1$d itens para economizar %2$s' ),
				'Add %1$d item to save %2$s'           => array( 'Adicione %1$d item para economizar %2$s', 'Adicione %1$d itens para economizar %2$s' ),
				'Choose at least one item.'            => 'Escolha pelo menos um item.',
				'Choose this product’s options first.' => 'Escolha primeiro as opções deste produto.',
				'Choose options for %s first.'         => 'Escolha primeiro as opções de %s.',
				'Multi-product offer'                  => 'Oferta de vários produtos',
				'Complete the pack'                    => 'Complete o kit',
				'Buy 1'                                => 'Compre 1',
				'This bundle is currently out of stock.' => 'Este kit está esgotado no momento.',
				'This bundle can’t be added right now. Unavailable: %s.' => 'Este kit não pode ser adicionado agora. Indisponível: %s.',
				'+%d more'                             => array( '+%d outro', '+%d outros' ),
				"bundle offer line\4Offer"           => 'Oferta',
				'%s - Bundle'                          => '%s - Kit',
				'Bundle'                               => 'Kit',
				'Fixed Bundle'                         => 'Kit fixo',
				'Frequently Bought Together'           => 'Frequentemente comprados juntos',
				'Select options first'                 => 'Selecione primeiro as opções',
				'Show all %d options'                  => 'Ver todas as %d opções',
				'Show fewer options'                   => 'Ver menos opções',
				'Done'                                 => 'Concluído',
				'Bundle added to your cart.'           => 'Kit adicionado ao seu carrinho.',
				'This bundle is no longer available. Please refresh the page and try again.' => 'Este kit não está mais disponível. Atualize a página e tente novamente.',
				'That option is no longer available. Please choose another and try again.' => 'Essa opção não está mais disponível. Escolha outra e tente novamente.',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => 'Alguns itens da sua seleção não podem ser adicionados. Revise sua seleção e tente novamente.',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'Um ou mais itens deste kit estão fora de estoque, por isso o kit não pode ser adicionado agora.',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => 'Não há estoque suficiente para adicionar este kit. Reduza a quantidade e tente novamente.',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => 'Sua seleção não atende aos requisitos deste kit. Ajuste a quantidade e tente novamente.',
				'Please add items to your bundle before adding to cart.' => 'Adicione itens ao seu kit antes de adicioná-lo ao carrinho.',
				'Your selection is too large. Please reduce the number of items and try again.' => 'Sua seleção é grande demais. Reduza o número de itens e tente novamente.',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'Não foi possível acessar seu carrinho. Atualize a página e tente novamente.',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'Esta página ficou aberta por um tempo e sua sessão expirou. Atualize a página e tente novamente.',
				'We couldn’t add this bundle to your cart. Please try again.' => 'Não foi possível adicionar este kit ao seu carrinho. Tente novamente.',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => 'Desculpe, não foi possível adicionar este kit ao seu carrinho. Tente novamente.',
				"bundle item checkbox\4Add %s"         => 'Adicionar %s',
				'The bundle sets this price.'          => 'Este preço é definido pelo kit.',
				'The bundle sets the quantity.'        => 'A quantidade é definida pelo kit.',
				'An item in this bundle is out of stock, so it can’t be added.' => 'Um item deste kit está fora de estoque, por isso ele não pode ser adicionado.',
				'%s - Change'                          => '%s - Alterar',
				'Complete your selection above to add it to your order.' => 'Conclua sua seleção acima para adicioná-lo ao seu pedido.',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'Você só pode ter %1$d deste kit no seu carrinho: “%2$s” é limitado por pedido.',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '“%s” não está mais disponível por esse preço e foi removido do seu carrinho.', '“%s” não estão mais disponíveis por esse preço e foram removidos do seu carrinho.' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%s foi removido do seu carrinho porque um produto dele não está mais disponível.', '%s foram removidos do seu carrinho porque um produto de cada um não está mais disponível.' ),
				'Your bundle'                          => 'Seu kit',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'Esse item só pode ser comprado como parte de um kit, por isso não foi adicionado ao seu carrinho.',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '“%s” só pode ser comprado uma vez por pedido, por isso este kit não pode ser adicionado.',
				'“%s” is out of stock, so this bundle can’t be added.' => '“%s” está fora de estoque, por isso este kit não pode ser adicionado.',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'Não há estoque suficiente de “%s” para este kit. Reduza a quantidade e tente novamente.',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( 'Resta apenas %1$d de “%2$s” e %3$d já está no seu carrinho, então os %4$d deste kit não cabem. Reduza a quantidade.', 'Restam apenas %1$d de “%2$s” e %3$d já estão no seu carrinho, então os %4$d deste kit não cabem. Reduza a quantidade.' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( 'Resta apenas %1$d de “%2$s”, mas este kit precisa de %3$d. Reduza a quantidade.', 'Restam apenas %1$d de “%2$s”, mas este kit precisa de %3$d. Reduza a quantidade.' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => 'Sem “%s”, o restante desse kit não tem mais desconto. Adicione-o novamente para voltar a economizar.',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '“%s” não tem mais o desconto do kit, por isso agora está pelo preço normal.', '“%s” não têm mais o desconto do kit, por isso agora estão pelo preço normal.' ),
				'Limit one per order'                  => 'Limite de um por pedido',
				'Insufficient stock'                   => 'Estoque insuficiente',
				'(only %s left in stock)'              => '(apenas %s em estoque)',
				'Bundle price'                         => 'Preço do kit',
			),
			'it' => array(
				'plural-forms'                         => $two,
				'Hide %d item'                         => array( 'Nascondi %d prodotto', 'Nascondi %d prodotti' ),
				'Show %d item'                         => array( 'Mostra %d prodotto', 'Mostra %d prodotti' ),
				'This item:'                           => 'Questo articolo:',
				'This item: %s'                        => 'Questo articolo: %s',
				'Total:'                               => 'Totale:',
				'You save %s'                          => 'Risparmi %s',
				'Frequently bought together'           => 'Spesso acquistati insieme',
				'Already in your cart'                 => 'Già nel carrello',
				'Add %d item to cart'                  => array( 'Aggiungi %d articolo al carrello', 'Aggiungi %d articoli al carrello' ),
				'Add %1$d more item to save %2$s'      => array( 'Aggiungi ancora %1$d articolo per risparmiare %2$s', 'Aggiungi ancora %1$d articoli per risparmiare %2$s' ),
				'Add %1$d item to save %2$s'           => array( 'Aggiungi %1$d articolo per risparmiare %2$s', 'Aggiungi %1$d articoli per risparmiare %2$s' ),
				'Choose at least one item.'            => 'Scegli almeno un articolo.',
				'Choose this product’s options first.' => 'Scegli prima le opzioni di questo prodotto.',
				'Choose options for %s first.'         => 'Scegli prima le opzioni di %s.',
				'Multi-product offer'                  => 'Offerta multiprodotto',
				'Complete the pack'                    => 'Completa il set',
				'Buy 1'                                => 'Compra 1',
				'This bundle is currently out of stock.' => 'Questo pacchetto è attualmente esaurito.',
				'This bundle can’t be added right now. Unavailable: %s.' => 'Questo pacchetto non può essere aggiunto ora. Non disponibile: %s.',
				'+%d more'                             => array( '+%d altro', '+%d altri' ),
				"bundle offer line\4Offer"           => 'Offerta',
				'%s - Bundle'                          => '%s - Pacchetto',
				'Bundle'                               => 'Pacchetto',
				'Fixed Bundle'                         => 'Pacchetto fisso',
				'Frequently Bought Together'           => 'Spesso acquistati insieme',
				'Select options first'                 => 'Seleziona prima le opzioni',
				'Show all %d options'                  => 'Mostra tutte le %d opzioni',
				'Show fewer options'                   => 'Mostra meno opzioni',
				'Done'                                 => 'Fatto',
				'Bundle added to your cart.'           => 'Pacchetto aggiunto al carrello.',
				'This bundle is no longer available. Please refresh the page and try again.' => 'Questo pacchetto non è più disponibile. Aggiorna la pagina e riprova.',
				'That option is no longer available. Please choose another and try again.' => 'Questa opzione non è più disponibile. Scegline un’altra e riprova.',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => 'Alcuni articoli della tua selezione non possono essere aggiunti. Controlla la selezione e riprova.',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'Uno o più articoli di questo pacchetto sono esauriti, quindi il pacchetto non può essere aggiunto ora.',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => 'Le scorte non bastano per aggiungere questo pacchetto. Riduci la quantità e riprova.',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => 'La tua selezione non soddisfa i requisiti di questo pacchetto. Modifica la quantità e riprova.',
				'Please add items to your bundle before adding to cart.' => 'Aggiungi articoli al pacchetto prima di metterlo nel carrello.',
				'Your selection is too large. Please reduce the number of items and try again.' => 'La tua selezione è troppo grande. Riduci il numero di articoli e riprova.',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'Non è stato possibile raggiungere il carrello. Aggiorna la pagina e riprova.',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'Questa pagina è aperta da un po’ e la sessione è scaduta. Aggiorna la pagina e riprova.',
				'We couldn’t add this bundle to your cart. Please try again.' => 'Non è stato possibile aggiungere questo pacchetto al carrello. Riprova.',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => 'Spiacenti, non è stato possibile aggiungere questo pacchetto al carrello. Riprova.',
				"bundle item checkbox\4Add %s"         => 'Aggiungi %s',
				'The bundle sets this price.'          => 'Il prezzo è fissato dal pacchetto.',
				'The bundle sets the quantity.'        => 'La quantità è fissata dal pacchetto.',
				'An item in this bundle is out of stock, so it can’t be added.' => 'Un articolo di questo pacchetto è esaurito, quindi non può essere aggiunto.',
				'%s - Change'                          => '%s - Modifica',
				'Complete your selection above to add it to your order.' => 'Completa la selezione qui sopra per aggiungerlo all’ordine.',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'Puoi avere solo %1$d di questo pacchetto nel carrello: “%2$s” è limitato per ordine.',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '“%s” non è più disponibile a quel prezzo ed è stato rimosso dal carrello.', '“%s” non sono più disponibili a quel prezzo e sono stati rimossi dal carrello.' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%s è stato rimosso dal carrello perché un suo prodotto non è più disponibile.', '%s sono stati rimossi dal carrello perché un prodotto di ciascuno non è più disponibile.' ),
				'Your bundle'                          => 'Il tuo pacchetto',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'Questo articolo si può acquistare solo come parte di un pacchetto, quindi non è stato aggiunto al carrello.',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '“%s” si può acquistare una sola volta per ordine, quindi questo pacchetto non può essere aggiunto.',
				'“%s” is out of stock, so this bundle can’t be added.' => '“%s” è esaurito, quindi questo pacchetto non può essere aggiunto.',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'Le scorte di “%s” non bastano per questo pacchetto. Riduci la quantità e riprova.',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( 'Di “%2$s” ne resta solo %1$d e %3$d è già nel carrello, quindi le %4$d unità di questo pacchetto non ci stanno. Riduci la quantità.', 'Di “%2$s” ne restano solo %1$d e %3$d sono già nel carrello, quindi le %4$d unità di questo pacchetto non ci stanno. Riduci la quantità.' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( 'Di “%2$s” ne resta solo %1$d, ma questo pacchetto ne richiede %3$d. Riduci la quantità.', 'Di “%2$s” ne restano solo %1$d, ma questo pacchetto ne richiede %3$d. Riduci la quantità.' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => 'Senza “%s”, il resto del pacchetto non è più scontato. Aggiungilo di nuovo per risparmiare.',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '“%s” non è più scontato come parte del pacchetto, quindi ora ha il prezzo normale.', '“%s” non sono più scontati come parte del pacchetto, quindi ora hanno il prezzo normale.' ),
				'Limit one per order'                  => 'Limite di uno per ordine',
				'Insufficient stock'                   => 'Scorte insufficienti',
				'(only %s left in stock)'              => '(solo %s disponibili)',
				'Bundle price'                         => 'Prezzo del pacchetto',
			),
			'nl' => array(
				'plural-forms'                         => $two,
				'Hide %d item'                         => array( '%d item verbergen', '%d items verbergen' ),
				'Show %d item'                         => array( '%d item tonen', '%d items tonen' ),
				'This item:'                           => 'Dit artikel:',
				'This item: %s'                        => 'Dit artikel: %s',
				'Total:'                               => 'Totaal:',
				'You save %s'                          => 'Je bespaart %s',
				'Frequently bought together'           => 'Vaak samen gekocht',
				'Already in your cart'                 => 'Al in je winkelwagen',
				'Add %d item to cart'                  => array( 'Voeg %d artikel toe aan winkelwagen', 'Voeg %d artikelen toe aan winkelwagen' ),
				'Add %1$d more item to save %2$s'      => array( 'Voeg nog %1$d artikel toe en bespaar %2$s', 'Voeg nog %1$d artikelen toe en bespaar %2$s' ),
				'Add %1$d item to save %2$s'           => array( 'Voeg %1$d artikel toe en bespaar %2$s', 'Voeg %1$d artikelen toe en bespaar %2$s' ),
				'Choose at least one item.'            => 'Kies ten minste één artikel.',
				'Choose this product’s options first.' => 'Kies eerst de opties van dit product.',
				'Choose options for %s first.'         => 'Kies eerst de opties voor %s.',
				'Multi-product offer'                  => 'Aanbieding met meerdere producten',
				'Complete the pack'                    => 'Maak het pakket compleet',
				'Buy 1'                                => 'Koop 1',
				'This bundle is currently out of stock.' => 'Dit pakket is momenteel niet op voorraad.',
				'This bundle can’t be added right now. Unavailable: %s.' => 'Dit pakket kan nu niet worden toegevoegd. Niet beschikbaar: %s.',
				'+%d more'                             => array( '+%d andere', '+%d andere' ),
				"bundle offer line\4Offer"           => 'Aanbieding',
				'%s - Bundle'                          => '%s - Pakket',
				'Bundle'                               => 'Pakket',
				'Fixed Bundle'                         => 'Vast pakket',
				'Frequently Bought Together'           => 'Vaak samen gekocht',
				'Select options first'                 => 'Kies eerst de opties',
				'Show all %d options'                  => 'Alle %d opties tonen',
				'Show fewer options'                   => 'Minder opties tonen',
				'Done'                                 => 'Klaar',
				'Bundle added to your cart.'           => 'Pakket toegevoegd aan je winkelwagen.',
				'This bundle is no longer available. Please refresh the page and try again.' => 'Dit pakket is niet meer beschikbaar. Vernieuw de pagina en probeer het opnieuw.',
				'That option is no longer available. Please choose another and try again.' => 'Die optie is niet meer beschikbaar. Kies een andere en probeer het opnieuw.',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => 'Sommige artikelen in je selectie kunnen niet worden toegevoegd. Controleer je selectie en probeer het opnieuw.',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'Een of meer artikelen in dit pakket zijn niet op voorraad, dus het pakket kan nu niet worden toegevoegd.',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => 'Er is niet genoeg voorraad om dit pakket toe te voegen. Verlaag het aantal en probeer het opnieuw.',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => 'Je selectie voldoet niet aan de voorwaarden van dit pakket. Pas het aantal aan en probeer het opnieuw.',
				'Please add items to your bundle before adding to cart.' => 'Voeg artikelen aan je pakket toe voordat je het in je winkelwagen plaatst.',
				'Your selection is too large. Please reduce the number of items and try again.' => 'Je selectie is te groot. Verminder het aantal artikelen en probeer het opnieuw.',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'We konden je winkelwagen niet bereiken. Vernieuw de pagina en probeer het opnieuw.',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'Deze pagina staat al een tijd open, waardoor je sessie is verlopen. Vernieuw de pagina en probeer het opnieuw.',
				'We couldn’t add this bundle to your cart. Please try again.' => 'We konden dit pakket niet aan je winkelwagen toevoegen. Probeer het opnieuw.',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => 'Sorry, dit pakket kon niet aan je winkelwagen worden toegevoegd. Probeer het opnieuw.',
				"bundle item checkbox\4Add %s"         => '%s toevoegen',
				'The bundle sets this price.'          => 'Deze prijs wordt door het pakket bepaald.',
				'The bundle sets the quantity.'        => 'Het aantal wordt door het pakket bepaald.',
				'An item in this bundle is out of stock, so it can’t be added.' => 'Een artikel in dit pakket is niet op voorraad, dus het kan niet worden toegevoegd.',
				'%s - Change'                          => '%s - Wijzigen',
				'Complete your selection above to add it to your order.' => 'Voltooi hierboven je selectie om het aan je bestelling toe te voegen.',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'Je kunt maar %1$d van dit pakket in je winkelwagen hebben: ‘%2$s’ is beperkt per bestelling.',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '‘%s’ is niet meer verkrijgbaar voor die prijs en is uit je winkelwagen verwijderd.', '‘%s’ zijn niet meer verkrijgbaar voor die prijs en zijn uit je winkelwagen verwijderd.' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%s is uit je winkelwagen verwijderd omdat een product erin niet meer beschikbaar is.', '%s zijn uit je winkelwagen verwijderd omdat in elk ervan een product niet meer beschikbaar is.' ),
				'Your bundle'                          => 'Je pakket',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'Dit artikel is alleen als onderdeel van een pakket te koop en is daarom niet aan je winkelwagen toegevoegd.',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '‘%s’ kan maar één keer per bestelling worden gekocht, dus dit pakket kan niet worden toegevoegd.',
				'“%s” is out of stock, so this bundle can’t be added.' => '‘%s’ is niet op voorraad, dus dit pakket kan niet worden toegevoegd.',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'Er is niet genoeg voorraad van ‘%s’ voor dit pakket. Verlaag het aantal en probeer het opnieuw.',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( 'Er is nog maar %1$d van ‘%2$s’ over en er zit al %3$d in je winkelwagen, dus de %4$d van dit pakket passen niet. Verlaag het aantal.', 'Er zijn nog maar %1$d van ‘%2$s’ over en er zitten al %3$d in je winkelwagen, dus de %4$d van dit pakket passen niet. Verlaag het aantal.' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( 'Er is nog maar %1$d van ‘%2$s’ over, maar dit pakket heeft er %3$d nodig. Verlaag het aantal.', 'Er zijn nog maar %1$d van ‘%2$s’ over, maar dit pakket heeft er %3$d nodig. Verlaag het aantal.' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => 'Zonder ‘%s’ is de rest van dat pakket niet meer afgeprijsd. Voeg het weer toe om opnieuw te besparen.',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '‘%s’ is niet meer afgeprijsd als onderdeel van het pakket en kost nu de normale prijs.', '‘%s’ zijn niet meer afgeprijsd als onderdeel van het pakket en kosten nu de normale prijs.' ),
				'Limit one per order'                  => 'Maximaal één per bestelling',
				'Insufficient stock'                   => 'Onvoldoende voorraad',
				'(only %s left in stock)'              => '(nog maar %s op voorraad)',
				'Bundle price'                         => 'Pakketprijs',
			),
			'pl' => array(
				'plural-forms'                         => 'nplurals=3; plural=(n == 1) ? 0 : ((n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14)) ? 1 : 2);',
				'Hide %d item'                         => array( 'Ukryj %d element', 'Ukryj %d elementy', 'Ukryj %d elementów' ),
				'Show %d item'                         => array( 'Pokaż %d element', 'Pokaż %d elementy', 'Pokaż %d elementów' ),
				'This item:'                           => 'Ten produkt:',
				'This item: %s'                        => 'Ten produkt: %s',
				'Total:'                               => 'Razem:',
				'You save %s'                          => 'Oszczędzasz %s',
				'Frequently bought together'           => 'Często kupowane razem',
				'Already in your cart'                 => 'Już w koszyku',
				'Add %d item to cart'                  => array( 'Dodaj %d produkt do koszyka', 'Dodaj %d produkty do koszyka', 'Dodaj %d produktów do koszyka' ),
				'Add %1$d more item to save %2$s'      => array( 'Dodaj jeszcze %1$d produkt, aby zaoszczędzić %2$s', 'Dodaj jeszcze %1$d produkty, aby zaoszczędzić %2$s', 'Dodaj jeszcze %1$d produktów, aby zaoszczędzić %2$s' ),
				'Add %1$d item to save %2$s'           => array( 'Dodaj %1$d produkt, aby zaoszczędzić %2$s', 'Dodaj %1$d produkty, aby zaoszczędzić %2$s', 'Dodaj %1$d produktów, aby zaoszczędzić %2$s' ),
				'Choose at least one item.'            => 'Wybierz co najmniej jeden produkt.',
				'Choose this product’s options first.' => 'Najpierw wybierz opcje tego produktu.',
				'Choose options for %s first.'         => 'Najpierw wybierz opcje dla %s.',
				'Multi-product offer'                  => 'Zestaw produktów',
				'Complete the pack'                    => 'Uzupełnij zestaw',
				'Buy 1'                                => 'Kup 1',
				'This bundle is currently out of stock.' => 'Ten zestaw jest obecnie niedostępny.',
				'This bundle can’t be added right now. Unavailable: %s.' => 'Tego zestawu nie można teraz dodać. Niedostępne: %s.',
				'+%d more'                             => array( '+%d inny', '+%d inne', '+%d innych' ),
				"bundle offer line\4Offer"           => 'Oferta',
				'%s - Bundle'                          => '%s - Zestaw',
				'Bundle'                               => 'Zestaw',
				'Fixed Bundle'                         => 'Stały zestaw',
				'Frequently Bought Together'           => 'Często kupowane razem',
				'Select options first'                 => 'Najpierw wybierz opcje',
				'Show all %d options'                  => 'Pokaż wszystkie opcje (%d)',
				'Show fewer options'                   => 'Pokaż mniej opcji',
				'Done'                                 => 'Gotowe',
				'Bundle added to your cart.'           => 'Zestaw dodano do koszyka.',
				'This bundle is no longer available. Please refresh the page and try again.' => 'Ten zestaw nie jest już dostępny. Odśwież stronę i spróbuj ponownie.',
				'That option is no longer available. Please choose another and try again.' => 'Ta opcja nie jest już dostępna. Wybierz inną i spróbuj ponownie.',
				'Some of the items in your selection can’t be added. Please review your selection and try again.' => 'Niektórych produktów z Twojego wyboru nie można dodać. Sprawdź swój wybór i spróbuj ponownie.',
				'One or more items in this bundle are out of stock, so the bundle can’t be added right now.' => 'Co najmniej jeden produkt z tego zestawu jest niedostępny, więc nie można go teraz dodać.',
				'There isn’t enough stock to add this bundle. Please reduce the quantity and try again.' => 'Brak wystarczającej ilości w magazynie, aby dodać ten zestaw. Zmniejsz ilość i spróbuj ponownie.',
				'Your selection doesn’t meet this bundle’s requirements. Please adjust the quantity and try again.' => 'Twój wybór nie spełnia wymagań tego zestawu. Zmień ilość i spróbuj ponownie.',
				'Please add items to your bundle before adding to cart.' => 'Dodaj produkty do zestawu, zanim dodasz go do koszyka.',
				'Your selection is too large. Please reduce the number of items and try again.' => 'Wybrano zbyt wiele produktów. Zmniejsz ich liczbę i spróbuj ponownie.',
				'We couldn’t reach your cart. Please refresh the page and try again.' => 'Nie udało się połączyć z koszykiem. Odśwież stronę i spróbuj ponownie.',
				'This page has been open a while, so your session expired. Please refresh the page and try again.' => 'Ta strona była otwarta zbyt długo i Twoja sesja wygasła. Odśwież stronę i spróbuj ponownie.',
				'We couldn’t add this bundle to your cart. Please try again.' => 'Nie udało się dodać tego zestawu do koszyka. Spróbuj ponownie.',
				'Sorry, this bundle couldn’t be added to your cart. Please try again.' => 'Niestety nie udało się dodać tego zestawu do koszyka. Spróbuj ponownie.',
				"bundle item checkbox\4Add %s"         => 'Dodaj %s',
				'The bundle sets this price.'          => 'Tę cenę ustala zestaw.',
				'The bundle sets the quantity.'        => 'Ilość ustala zestaw.',
				'An item in this bundle is out of stock, so it can’t be added.' => 'Jeden z produktów tego zestawu jest niedostępny, więc nie można go dodać.',
				'%s - Change'                          => '%s - Zmień',
				'Complete your selection above to add it to your order.' => 'Dokończ wybór powyżej, aby dodać go do zamówienia.',
				'You can only have %1$d of this bundle in your cart: “%2$s” is limited per order.' => 'W koszyku możesz mieć tylko %1$d szt. tego zestawu: „%2$s” ma limit na zamówienie.',
				'"%s" is no longer available at that price and has been removed from your cart.' => array( '„%s” nie jest już dostępny w tej cenie i został usunięty z koszyka.', '„%s” nie są już dostępne w tej cenie i zostały usunięte z koszyka.', '„%s” nie są już dostępne w tej cenie i zostały usunięte z koszyka.' ),
				'%s has been removed from your cart because a product in it is no longer available.' => array( '%s usunięto z koszyka, ponieważ jeden z jego produktów nie jest już dostępny.', '%s usunięto z koszyka, ponieważ w każdym z nich jeden produkt nie jest już dostępny.', '%s usunięto z koszyka, ponieważ w każdym z nich jeden produkt nie jest już dostępny.' ),
				'Your bundle'                          => 'Twój zestaw',
				'That item can only be bought as part of a bundle, so it was not added to your cart.' => 'Ten produkt można kupić tylko w zestawie, więc nie został dodany do koszyka.',
				'“%s” can only be bought once per order, so this bundle can’t be added.' => '„%s” można kupić tylko raz na zamówienie, więc nie można dodać tego zestawu.',
				'“%s” is out of stock, so this bundle can’t be added.' => '„%s” jest niedostępny, więc nie można dodać tego zestawu.',
				'There isn’t enough stock of “%s” for this bundle. Please reduce the quantity and try again.' => 'Brak wystarczającej ilości „%s” dla tego zestawu. Zmniejsz ilość i spróbuj ponownie.',
				'Only %1$d of “%2$s” is left and %3$d is already in your cart, so this bundle’s %4$d won’t fit. Please reduce the quantity.' => array( 'Została tylko %1$d szt. „%2$s”, a w koszyku jest już %3$d szt., więc %4$d szt. z tego zestawu się nie zmieści. Zmniejsz ilość.', 'Zostały tylko %1$d szt. „%2$s”, a w koszyku jest już %3$d szt., więc %4$d szt. z tego zestawu się nie zmieści. Zmniejsz ilość.', 'Zostało tylko %1$d szt. „%2$s”, a w koszyku jest już %3$d szt., więc %4$d szt. z tego zestawu się nie zmieści. Zmniejsz ilość.' ),
				'Only %1$d of “%2$s” is left, but this bundle needs %3$d. Please reduce the quantity.' => array( 'Została tylko %1$d szt. „%2$s”, a ten zestaw wymaga %3$d szt. Zmniejsz ilość.', 'Zostały tylko %1$d szt. „%2$s”, a ten zestaw wymaga %3$d szt. Zmniejsz ilość.', 'Zostało tylko %1$d szt. „%2$s”, a ten zestaw wymaga %3$d szt. Zmniejsz ilość.' ),
				'Without "%s", the rest of that set is no longer discounted. Add it back to save again.' => 'Bez „%s” reszta zestawu nie jest już objęta rabatem. Dodaj go ponownie, aby znów oszczędzać.',
				'"%s" is no longer discounted as part of its set, so it is now at its regular price.' => array( '„%s” nie jest już objęty rabatem zestawu, więc ma teraz cenę regularną.', '„%s” nie są już objęte rabatem zestawu, więc mają teraz cenę regularną.', '„%s” nie są już objęte rabatem zestawu, więc mają teraz cenę regularną.' ),
				'Limit one per order'                  => 'Limit: jedna sztuka na zamówienie',
				'Insufficient stock'                   => 'Niewystarczający stan magazynowy',
				'(only %s left in stock)'              => '(zostało tylko %s szt.)',
				'Bundle price'                         => 'Cena zestawu',
			),
		);

		/**
		 * Built-in words for shopper text, used where the store has no translation of it
		 * (a language pack or Loco Translate always wins).
		 *
		 * Keyed by language code ('de') or full locale ('de_CH'), then by the English source
		 * string. A counted string ('Hide %d item') lists its forms in the language's plural
		 * order, `%d` standing for the count; a plain string maps to its words. An optional
		 * 'plural-forms' entry takes the gettext Plural-Forms header ('nplurals=3; plural=...;');
		 * without it the site's own WordPress translation supplies the rule, else n != 1.
		 *
		 * @param array $all Words by language.
		 */
		$all = apply_filters( 'wffn_bundles_builtin_translations', $all );

		return is_array( $all ) ? $all : array();
	}

	/**
	 * Which plural form a count takes: the entry's rule, else the rule of the site's own
	 * WordPress translation when it is in the same language, else n != 1.
	 *
	 * @param array  $entry The language's entry.
	 * @param int    $count The count.
	 * @param string $lang  The store's language code.
	 * @return int
	 */
	private static function plural_index( array $entry, $count, $lang ) {
		$header = (string) ( $entry['plural-forms'] ?? '' );
		if ( '' === $header && class_exists( 'WP_Translation_Controller' ) ) {
			$headers = \WP_Translation_Controller::get_instance()->get_headers( 'default' );
			$site    = strtolower( (string) strtok( (string) ( $headers['Language'] ?? '' ), '_' ) );
			$header  = $site === $lang ? (string) ( $headers['Plural-Forms'] ?? '' ) : '';
		}
		$rule = self::rule( $header );

		return $rule ? (int) $rule->get( $count ) : ( 1 === $count ? 0 : 1 );
	}

	/**
	 * A Plural-Forms header as WordPress's own evaluator, false when it does not parse.
	 *
	 * @param string $header Plural-Forms header.
	 * @return \Plural_Forms|false
	 */
	private static function rule( $header ) {
		if ( ! preg_match( '/plural\s*=\s*(.+?)\s*;?\s*$/s', $header, $m ) || ! class_exists( 'Plural_Forms' ) ) {
			return false;
		}
		$expression = $m[1];
		if ( ! array_key_exists( $expression, self::$rules ) ) {
			try {
				self::$rules[ $expression ] = new \Plural_Forms( $expression );
			} catch ( \Throwable $e ) {
				self::$rules[ $expression ] = false;
			}
		}

		return self::$rules[ $expression ];
	}
}
