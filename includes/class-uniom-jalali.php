<?php
/**
 * Lightweight zero-dependency Gregorian to Jalali (Solar Hijri) converter
 * and Persian/Arabic numeral helper.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Jalali {

	/** @var string[] Persian month names (1-indexed). */
	private static $months_fa = array(
		1  => 'فروردین',
		2  => 'اردیبهشت',
		3  => 'خرداد',
		4  => 'تیر',
		5  => 'مرداد',
		6  => 'شهریور',
		7  => 'مهر',
		8  => 'آبان',
		9  => 'آذر',
		10 => 'دی',
		11 => 'بهمن',
		12 => 'اسفند',
	);

	/** @var string[] English transliterated Jalali month names (1-indexed). */
	private static $months_en = array(
		1  => 'Farvardin',
		2  => 'Ordibehesht',
		3  => 'Khordad',
		4  => 'Tir',
		5  => 'Mordad',
		6  => 'Shahrivar',
		7  => 'Mehr',
		8  => 'Aban',
		9  => 'Azar',
		10 => 'Dey',
		11 => 'Bahman',
		12 => 'Esfand',
	);

	/**
	 * Convert Persian (۰-۹) and Arabic-Indic (٠-٩) digits to ASCII (0-9).
	 *
	 * @param string $input Input string.
	 * @return string
	 */
	public static function to_latin_digits( $input ) {
		$from = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' );
		$to   = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
		return str_replace( $from, $to, (string) $input );
	}

	/**
	 * Convert ASCII digits to Persian digits when the current locale is fa_*.
	 *
	 * @param string|int|float $input Input value.
	 * @return string
	 */
	public static function localize_digits( $input ) {
		$str = (string) $input;
		if ( ! self::is_persian() ) {
			return $str;
		}
		return self::to_persian_digits( $str );
	}

	/**
	 * Convert ASCII digits to Persian digits unconditionally.
	 *
	 * @param string $input Input string.
	 * @return string
	 */
	public static function to_persian_digits( $input ) {
		return strtr(
			(string) $input,
			array(
				'0' => '۰',
				'1' => '۱',
				'2' => '۲',
				'3' => '۳',
				'4' => '۴',
				'5' => '۵',
				'6' => '۶',
				'7' => '۷',
				'8' => '۸',
				'9' => '۹',
			)
		);
	}

	/**
	 * Is the current WordPress locale Persian?
	 *
	 * @return bool
	 */
	public static function is_persian() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return 0 === strpos( (string) $locale, 'fa' );
	}

	/**
	 * Return active language code ('fa', 'ar', or 'en') for API Accept-Language header.
	 *
	 * @return string
	 */
	public static function locale_code() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$locale = strtolower( (string) $locale );
		if ( 0 === strpos( $locale, 'fa' ) ) {
			return 'fa';
		}
		if ( 0 === strpos( $locale, 'ar' ) ) {
			return 'ar';
		}
		return 'en';
	}

	/**
	 * Convert Gregorian year/month/day to Jalali [jy, jm, jd].
	 *
	 * @param int $gy Gregorian year.
	 * @param int $gm Gregorian month (1-12).
	 * @param int $gd Gregorian day (1-31).
	 * @return int[] [year, month, day]
	 */
	public static function to_jalali( $gy, $gm, $gd ) {
		$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
		$gy2   = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
		$days  = 355666 + ( 365 * $gy ) + (int) floor( ( $gy2 + 3 ) / 4 ) - (int) floor( ( $gy2 + 99 ) / 100 ) + (int) floor( ( $gy2 + 399 ) / 400 ) + $gd + $g_d_m[ $gm - 1 ];
		$jy    = -1595 + ( 33 * (int) floor( $days / 12053 ) );
		$days %= 12053;
		$jy   += 4 * (int) floor( $days / 1461 );
		$days %= 1461;
		if ( $days > 365 ) {
			$jy   += (int) floor( ( $days - 1 ) / 365 );
			$days  = ( $days - 1 ) % 365;
		}
		if ( $days < 186 ) {
			$jm = 1 + (int) floor( $days / 31 );
			$jd = 1 + ( $days % 31 );
		} else {
			$jm = 7 + (int) floor( ( $days - 186 ) / 30 );
			$jd = 1 + ( ( $days - 186 ) % 30 );
		}
		return array( (int) $jy, (int) $jm, (int) $jd );
	}

	/**
	 * Format a UTC MySQL datetime (or unix timestamp) in site timezone,
	 * using Jalali when the WordPress locale is Persian.
	 *
	 * @param string|int $datetime  UTC 'Y-m-d H:i:s' string or unix timestamp.
	 * @param bool       $with_time Include HH:MM.
	 * @return string
	 */
	public static function format_datetime( $datetime, $with_time = true ) {
		if ( is_numeric( $datetime ) ) {
			$ts = (int) $datetime;
		} elseif ( is_string( $datetime ) && '' !== trim( $datetime ) ) {
			$dt = date_create_immutable( $datetime, new DateTimeZone( 'UTC' ) );
			$ts = $dt ? $dt->getTimestamp() : 0;
		} else {
			$ts = 0;
		}

		if ( $ts <= 0 ) {
			return '';
		}

		$tz    = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$local = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz );

		if ( self::is_persian() ) {
			list( $jy, $jm, $jd ) = self::to_jalali( (int) $local->format( 'Y' ), (int) $local->format( 'n' ), (int) $local->format( 'j' ) );
			$date                 = sprintf( '%d %s %d', $jd, self::$months_fa[ $jm ], $jy );
			$out                  = $with_time ? $date . ' - ' . $local->format( 'H:i' ) : $date;
			return self::to_persian_digits( $out );
		}

		$fmt = $with_time ? ( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : get_option( 'date_format' );
		return wp_date( $fmt, $ts, $tz );
	}

	/**
	 * Format a Jalali period string like "1405-09" into Persian ("آذر ۱۴۰۵")
	 * for Persian locales or Latin transliteration ("Azar 1405") otherwise.
	 *
	 * @param string $period Period 'YYYY-MM'.
	 * @return string
	 */
	public static function format_period( $period ) {
		$period = trim( (string) $period );
		if ( ! preg_match( '/^(\d{4})-(\d{2})$/', $period, $m ) ) {
			return $period;
		}
		$year  = (int) $m[1];
		$month = (int) $m[2];
		if ( $year >= 1300 && $year <= 1600 && isset( self::$months_fa[ $month ] ) ) {
			if ( self::is_persian() ) {
				return self::to_persian_digits( self::$months_fa[ $month ] . ' ' . $year );
			}
			return self::$months_en[ $month ] . ' ' . $year;
		}
		return $period;
	}
}
