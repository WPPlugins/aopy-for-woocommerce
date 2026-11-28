<?php
/**
 * class-cdm-ad-share-texts.php
 *
 * The approved wording of the checkout box "share my orders with Meta, Google and TikTok" (R1-884),
 * variant A of .claude/handoffs/2026-10-27_truedata-gdpr/CHECKOUT-CONSENT-WORDING.md, and the
 * withdrawal line of the order e-mails. Aopy keeps the same templates byte for byte
 * (src/lib/tracking/ad-share-consent-texts.ts) and refuses a grant whose text differs.
 *
 * Never through a translation function or a gettext filter: a language pack must not swap the sentence a shopper
 * agrees to for an unreviewed translation. Romanian and English only; any other language gets no box.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Aopy_Ad_Share_Texts {

	/** One version per language and checkout: the record names exactly what the shopper read. */
	const VERSIONS = array( 'A1.ro.classic', 'A1.ro.block', 'A1.en.classic', 'A1.en.block' );

	/**
	 * A classic version keeps the wording file's link as written; the classic checkout prints the
	 * sentence and an escaped link for the bracketed word. A block label cannot carry a link, so a
	 * block version ends with the address in plain text.
	 */
	const TEMPLATES = array(
		'A1.ro.classic' => 'Sunt de acord ca {shop} să trimită această comandă și comenzile mele viitoare către Meta, Google și TikTok, ca să măsoare și să îmbunătățească reclamele magazinului. Se trimit: numărul, data, valoarea și produsele comenzii, plus emailul și telefonul meu în formă codificată (hashed). Meta, Google și TikTok pot folosi aceste date și după propriile reguli. Este opțional și nu schimbă comanda. Îmi pot retrage acordul oricând, din linkul aflat în emailurile despre comandă. [Detalii]({privacy_url})',
		'A1.ro.block' => 'Sunt de acord ca {shop} să trimită această comandă și comenzile mele viitoare către Meta, Google și TikTok, ca să măsoare și să îmbunătățească reclamele magazinului. Se trimit: numărul, data, valoarea și produsele comenzii, plus emailul și telefonul meu în formă codificată (hashed). Meta, Google și TikTok pot folosi aceste date și după propriile reguli. Este opțional și nu schimbă comanda. Îmi pot retrage acordul oricând, din linkul aflat în emailurile despre comandă. Detalii despre partenerii de publicitate: {privacy_url}',
		'A1.en.classic' => 'I agree that {shop} may share this order and my future orders with Meta, Google and TikTok, to measure and improve the shop\'s ads. Shared: the order number, date, value and products, and my email and phone in coded (hashed) form. Meta, Google and TikTok may also use this data under their own terms. This is optional and does not change my order. I can withdraw at any time from the link in my order emails. [Details]({privacy_url})',
		'A1.en.block' => 'I agree that {shop} may share this order and my future orders with Meta, Google and TikTok, to measure and improve the shop\'s ads. Shared: the order number, date, value and products, and my email and phone in coded (hashed) form. Meta, Google and TikTok may also use this data under their own terms. This is optional and does not change my order. I can withdraw at any time from the link in my order emails. Details on advertising partners: {privacy_url}',
	);

	/** The line in the customer's order e-mails and on the order page. */
	const WITHDRAW_LINES = array(
		'ro' => 'Ai acceptat trimiterea comenzilor tale către Meta, Google și TikTok. Retrage acordul: {link}',
		'en' => 'You agreed to share your orders with Meta, Google and TikTok. Withdraw consent: {link}',
	);

	/**
	 * @param mixed $wp_locale A WordPress locale (ro_RO, en_GB).
	 * @return string|null 'ro', 'en', or null for every other language.
	 */
	public static function language( $wp_locale ) {
		if ( ! is_string( $wp_locale ) ) {
			return null;
		}
		if ( 1 === preg_match( '/^ro(?:_|$)/', $wp_locale ) ) {
			return 'ro';
		}
		return 1 === preg_match( '/^en(?:_|$)/', $wp_locale ) ? 'en' : null;
	}

	/**
	 * @param string $language ro|en
	 * @param string $surface  classic|block
	 * @return string
	 */
	public static function version( $language, $surface ) {
		return 'A1.' . $language . '.' . $surface;
	}

	/** @return bool */
	public static function is_version( $version ) {
		return is_string( $version ) && in_array( $version, self::VERSIONS, true );
	}

	/** @return string|null ro|en of a known version. */
	public static function version_language( $version ) {
		return self::is_version( $version ) ? explode( '.', $version )[1] : null;
	}

	/** @return string|null classic|block of a known version. */
	public static function version_surface( $version ) {
		return self::is_version( $version ) ? explode( '.', $version )[2] : null;
	}

	/**
	 * The text of a version with the shop's name and privacy page filled in: what the shopper read,
	 * stored on the order and sent to Aopy.
	 *
	 * @return string|null Null for an unknown version.
	 */
	public static function fill( $version, $shop, $privacy_url ) {
		if ( ! self::is_version( $version ) ) {
			return null;
		}
		return self::fill_template( self::TEMPLATES[ $version ], (string) $shop, (string) $privacy_url );
	}

	/** One pass (strtr), so a value that holds a placeholder is never filled again. */
	public static function fill_template( $template, $shop, $privacy_url ) {
		return strtr(
			$template,
			array(
				'{shop}'        => $shop,
				'{privacy_url}' => $privacy_url,
			)
		);
	}

	/**
	 * A classic version split for printing: the sentence before " [word](address)", and the word.
	 *
	 * @return array|null array( sentence, word ), null for a block or unknown version.
	 */
	public static function classic_parts( $version, $shop ) {
		if ( 'classic' !== self::version_surface( $version ) ) {
			return null;
		}
		$template = self::TEMPLATES[ $version ];
		if ( 1 !== preg_match( '/^(.*) \[([^\]]+)\]\(\{privacy_url\}\)$/su', $template, $m ) ) {
			return null;
		}
		return array( self::fill_template( $m[1], (string) $shop, '' ), $m[2] );
	}

	/**
	 * @param string $language ro|en
	 * @param string $link     The withdrawal address.
	 * @return string|null
	 */
	public static function withdraw_line( $language, $link ) {
		return isset( self::WITHDRAW_LINES[ $language ] ) ? str_replace( '{link}', (string) $link, self::WITHDRAW_LINES[ $language ] ) : null;
	}
}
