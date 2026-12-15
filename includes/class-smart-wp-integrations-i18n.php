<?php

/**
 * Define the internationalization functionality
 *
 * Loads and defines the internationalization files for this plugin
 * so that it is ready for translation.
 *
 * @link       https://freelancermartin.com
 * @since      1.0.0
 *
 * @package    Smart_Wp_Integrations
 * @subpackage Smart_Wp_Integrations/includes
 */

/**
 * Define the internationalization functionality.
 *
 * Loads and defines the internationalization files for this plugin
 * so that it is ready for translation.
 *
 * @since      1.0.0
 * @package    Smart_Wp_Integrations
 * @subpackage Smart_Wp_Integrations/includes
 * @author     Freelancer Martin <freelancermartin1@gmail.com>
 */
class Smart_Wp_Integrations_i18n {

	const DOMAIN = 'smart-wp-integrations';

	/**
	 * Plugina keel: seade swi_plugin_language (auto | et | en).
	 * auto = WordPressi keel (saidi / kasutaja profiili keel). Koodis on tekstid inglise keeles,
	 * eesti tõlge on failis languages/smart-wp-integrations-et.po (.mo / .l10n.php).
	 */
	public static function locale(): string {
		$choice = (string) get_option( 'swi_plugin_language', 'auto' );
		if ( 'et' === $choice ) return 'et';
		if ( 'en' === $choice ) return 'en_US';
		return determine_locale();
	}

	/**
	 * auto: tavaline WordPressi laadimine (keel = WordPressi keel, toetab ka keele vahetust e-kirjades).
	 * et / en: ainult selle plugina tekstid valitud keeles. load_textdomain() ei sobi, sest see vahetab
	 * WordPressi tõlkekontrolleri aktiivse keele ja rikuks teiste pluginate tõlked.
	 */
	public function load_plugin_textdomain() {
		self::reload();
		add_action( 'change_locale', [ __CLASS__, 'reload' ], 20 );
	}

	public static function reload(): void {
		global $l10n;
		$choice = (string) get_option( 'swi_plugin_language', 'auto' );
		unset( $l10n[ self::DOMAIN ] );

		if ( 'et' !== $choice && 'en' !== $choice ) {
			load_plugin_textdomain( self::DOMAIN, false, dirname( plugin_basename( dirname( __FILE__ ) ) ) . '/languages/' );
			return;
		}

		if ( 'et' === $choice ) {
			$mo = new MO();
			if ( $mo->import_from_file( dirname( __DIR__ ) . '/languages/' . self::DOMAIN . '-et.mo' ) ) {
				$l10n[ self::DOMAIN ] = $mo;
				return;
			}
		}
		// Inglise keel: tekstid koodis on juba inglise keeles
		$l10n[ self::DOMAIN ] = new NOOP_Translations();
	}
}
