<?php
/**
 * Depolama cephesi — hangi sürücünün konuşacağına burası karar verir.
 *
 * Çağıran taraf (REST uçları, panel) hangi sürücünün açık olduğunu bilmez;
 * Next.js sürümündeki `lib/files.ts` ile aynı yaklaşım. Böylece Drive'a
 * geçmek bir ayar değişikliği, kod değişikliği değil.
 *
 * @package SahraDavetiye
 */

defined( 'ABSPATH' ) || exit;

class Sahra_Storage {

	/** Fotoğraf başına üst sınır — Next sürümüyle aynı. */
	const MAX_BYTES = 26214400; // 25 MB

	const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif' );
	const AUDIO_TYPES = array( 'audio/mpeg', 'audio/mp3', 'audio/ogg', 'audio/wav', 'audio/x-m4a', 'audio/mp4', 'audio/aac' );

	/**
	 * Sesin GERÇEK türü → tarayıcıya söylenecek tür.
	 *
	 * WordPress'in kendi listesi `m4a`yı `audio/mpeg` sayıyor: iPhone'dan
	 * gelen bir m4a (AAC) `.mp3` adıyla kaydediliyor ve "MP3" diye
	 * sunuluyordu. `nosniff` ile birlikte Safari dosyanın içine bakmadan
	 * başlığa güveniyor ve çözemiyor. Tür bu yüzden dosyanın içinden
	 * okunup tek bir doğru ada indirgeniyor. `video/mp4` da burada: finfo
	 * sesten başka izi olmayan MP4 kabını sık sık böyle tanıyor.
	 */
	const AUDIO_REAL = array(
		'audio/mpeg'     => 'audio/mpeg',
		'audio/mp3'      => 'audio/mpeg',
		'audio/x-mpeg'   => 'audio/mpeg',
		'audio/mpeg3'    => 'audio/mpeg',
		'audio/x-mp3'    => 'audio/mpeg',
		'audio/mp4'      => 'audio/mp4',
		'audio/x-m4a'    => 'audio/mp4',
		'audio/m4a'      => 'audio/mp4',
		'video/mp4'      => 'audio/mp4',
		'audio/aac'      => 'audio/aac',
		'audio/x-aac'    => 'audio/aac',
		'audio/x-hx-aac-adts' => 'audio/aac',
		'audio/ogg'      => 'audio/ogg',
		'application/ogg' => 'audio/ogg',
		'audio/wav'      => 'audio/wav',
		'audio/x-wav'    => 'audio/wav',
		'audio/wave'     => 'audio/wav',
		'audio/vnd.wave' => 'audio/wav',
	);

	/** Kayıtlı dosyanın uzantısından sunulacak ses türü. */
	const AUDIO_BY_EXT = array(
		'mp3' => 'audio/mpeg',
		'm4a' => 'audio/mp4',
		'aac' => 'audio/aac',
		'ogg' => 'audio/ogg',
		'wav' => 'audio/wav',
	);

	/** @var Sahra_Storage_Driver|null */
	private static $driver = null;

	/** Seçili sürücü. Drive yapılandırılmamışsa yerelde kalınır. */
	public static function driver() {
		if ( null !== self::$driver ) {
			return self::$driver;
		}

		$ayar = Sahra_Settings::storage();

		if ( 'drive' === $ayar['driver'] ) {
			$drive = new Sahra_Storage_Drive( $ayar['drive'] );
			if ( true === $drive->ready() ) {
				self::$driver = $drive;
				return self::$driver;
			}
			/*
			 * Drive ayarı açık ama çalışmıyorsa yükleme tamamen durmasın:
			 * fotoğraf yerele düşer ve yönetici panelde uyarıyı görür.
			 * Misafirin masadaki QR'ı okuttuğu an bir yapılandırma hatası
			 * yüzünden eli boş kalması, kotadan daha kötü bir sonuç.
			 */
			Sahra_Settings::note_storage_fallback( $drive->ready() );
		}

		self::$driver = new Sahra_Storage_Local();
		return self::$driver;
	}

	/** Test/önbellek sıfırlama. */
	public static function reset() {
		self::$driver = null;
	}

	public static function put( $path, $file_name, $mime ) {
		return self::driver()->put( $path, $file_name, $mime );
	}

	public static function get( $id ) {
		return self::driver()->get( $id );
	}

	public static function delete( $id ) {
		return self::driver()->delete( $id );
	}

	/** Sıkıştırmadan sonra uzun kenarın en fazla kaç piksel olacağı. */
	const MAX_EDGE = 2000;

	/** JPEG kalitesi: 82 gözle fark edilmiyor, dosyayı yarıya indiriyor. */
	const QUALITY = 82;

	/**
	 * Görseli depoya yazmadan önce küçültür ve yeniden sıkıştırır.
	 *
	 * Telefondan gelen kare 4–8 MB ve 4000 piksel geniş; davetiyede en
	 * fazla 1000 piksel görünüyor. Sıkıştırmadan yüklemek Drive'ı
	 * gereksiz dolduruyor, misafirin mobil verisini yiyor ve galeriyi
	 * yavaşlatıyordu.
	 *
	 * Başarısızlık sessiz: dönüştürülemeyen dosya (HEIC desteği yoksa,
	 * bellek yetmezse) OLDUĞU GİBİ yükleniyor — yükleme sıkıştırma
	 * yüzünden hiç başarısız olmamalı.
	 *
	 * @param string $path Geçici dosya yolu.
	 * @param string $mime Doğrulanmış tür.
	 * @return array yol, mime, gecici (silinecek mi).
	 */
	public static function compress( $path, $mime ) {
		$oldugu_gibi = array( 'yol' => $path, 'mime' => $mime, 'gecici' => false );

		if ( ! in_array( $mime, self::IMAGE_TYPES, true ) ) {
			return $oldugu_gibi;
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return $oldugu_gibi;
		}

		/*
		 * Yön, küçültmeden ÖNCE piksellere işleniyor.
		 *
		 * Telefon dik çekilen kareyi yatay kaydedip yanına "döndürerek
		 * göster" (EXIF) notu düşüyor. GD kaydederken o notu siliyor:
		 * fotoğraf albümde yan duruyordu ve özgün dosya saklanmadığı için
		 * sonradan düzelmiyordu. Not okunamıyorsa (exif eklentisi yok)
		 * GD'ye hiç verilmiyor; büyük dosya, yan fotoğraftan iyidir.
		 */
		if ( 'image/jpeg' === $mime ) {
			if ( ! is_callable( 'exif_read_data' ) && $editor instanceof WP_Image_Editor_GD ) {
				return $oldugu_gibi;
			}
			if ( is_wp_error( $editor->maybe_exif_rotate() ) ) {
				return $oldugu_gibi;
			}
		}

		$boyut = $editor->get_size();
		if ( ! empty( $boyut['width'] ) && ! empty( $boyut['height'] )
			&& ( $boyut['width'] > self::MAX_EDGE || $boyut['height'] > self::MAX_EDGE ) ) {
			// Oran korunuyor; kırpma yok.
			$editor->resize( self::MAX_EDGE, self::MAX_EDGE, false );
		}

		$editor->set_quality( self::QUALITY );

		/*
		 * Çıktı JPEG: PNG'ye kaydedilen bir fotoğraf sıkışmıyor ve
		 * kalitesi de artmıyor. Saydamlık davetiye görsellerinde
		 * kullanılmıyor.
		 */
		/*
		 * wp_tempnam() wp-admin/includes/file.php'de; REST ve ön yüzde
		 * yüklü değil ve çağrı ölümcül hata veriyordu. get_temp_dir()
		 * her bağlamda var.
		 */
		$hedef = trailingslashit( get_temp_dir() ) . 'sahra-' . wp_generate_password( 12, false ) . '.jpg';
		$sonuc = $editor->save( $hedef, 'image/jpeg' );

		if ( is_wp_error( $sonuc ) || empty( $sonuc['path'] ) || ! file_exists( $sonuc['path'] ) ) {
			if ( file_exists( $hedef ) ) {
				wp_delete_file( $hedef );
			}
			return $oldugu_gibi;
		}

		// Sıkıştırma büyüttüyse özgün dosya kalıyor.
		if ( filesize( $sonuc['path'] ) >= filesize( $path ) ) {
			wp_delete_file( $sonuc['path'] );
			return $oldugu_gibi;
		}

		return array( 'yol' => $sonuc['path'], 'mime' => 'image/jpeg', 'gecici' => true );
	}

	/** Yüklenen dosyanın gerçekten kabul edilebilir olup olmadığı. */
	public static function validate_upload( $file, $allowed ) {
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'sahra_dosya', __( 'Dosya alınamadı.', 'sahra-davetiye' ), array( 'status' => 400 ) );
		}

		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return new WP_Error(
				'sahra_buyuk',
				__( 'Dosya çok büyük. En fazla 25 MB.', 'sahra-davetiye' ),
				array( 'status' => 413 )
			);
		}

		/*
		 * Tür, gönderilen başlıktan DEĞİL dosyanın kendisinden okunur:
		 * Content-Type istemcinin yazdığı bir metin, .php uzantılı bir
		 * dosyaya "image/png" demek serbest.
		 */
		if ( self::AUDIO_TYPES === $allowed ) {
			return self::validate_audio( $file );
		}

		$kontrol = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		$mime    = $kontrol['type'] ? $kontrol['type'] : '';

		if ( ! $mime && function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$mime  = finfo_file( $finfo, $file['tmp_name'] );
			finfo_close( $finfo );
		}

		if ( ! in_array( $mime, $allowed, true ) ) {
			return new WP_Error(
				'sahra_tur',
				__( 'Bu dosya türü kabul edilmiyor.', 'sahra-davetiye' ),
				array( 'status' => 400 )
			);
		}

		return $mime;
	}

	/**
	 * Ses dosyasının türü İÇERİKTEN okunur.
	 *
	 * Dosya adına bakan `wp_check_filetype_and_ext` iki yoldan yanılıyordu:
	 * m4a'yı mp3 sayıyordu (yukarıya bakın) ve iPhone kayıtlarını finfo
	 * `video/mp4` dediği için "tür uyuşmuyor" diye reddediyordu.
	 */
	private static function validate_audio( $file ) {
		$gercek = '';
		if ( function_exists( 'finfo_open' ) ) {
			$finfo  = finfo_open( FILEINFO_MIME_TYPE );
			$gercek = (string) finfo_file( $finfo, $file['tmp_name'] );
			finfo_close( $finfo );
		}

		// finfo yoksa ya da tanıyamadıysa uzantıya düşülür.
		if ( ! isset( self::AUDIO_REAL[ $gercek ] ) ) {
			$uzanti = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
			$gercek = ( '' === $gercek || 'application/octet-stream' === $gercek ) && isset( self::AUDIO_BY_EXT[ $uzanti ] )
				? self::AUDIO_BY_EXT[ $uzanti ]
				: '';
		}

		if ( ! isset( self::AUDIO_REAL[ $gercek ] ) ) {
			return new WP_Error(
				'sahra_tur',
				__( 'Bu ses dosyası türü kabul edilmiyor. MP3, M4A, OGG ya da WAV yükleyin.', 'sahra-davetiye' ),
				array( 'status' => 400 )
			);
		}

		return self::AUDIO_REAL[ $gercek ];
	}

	/** Çakışmayan, tahmin edilemeyen dosya adı. */
	public static function new_name( $mime ) {
		$uzanti = array(
			'image/jpeg'  => 'jpg',
			'image/png'   => 'png',
			'image/webp'  => 'webp',
			'image/heic'  => 'heic',
			'image/heif'  => 'heif',
			'audio/mpeg'  => 'mp3',
			'audio/mp3'   => 'mp3',
			'audio/ogg'   => 'ogg',
			'audio/wav'   => 'wav',
			'audio/x-m4a' => 'm4a',
			'audio/mp4'   => 'm4a',
			'audio/aac'   => 'aac',
		);

		$son = isset( $uzanti[ $mime ] ) ? $uzanti[ $mime ] : 'bin';
		return wp_generate_uuid4() . '.' . $son;
	}

	public static function mime_for( $file_name ) {
		// WordPress'in listesi m4a'yı audio/mpeg sayıyor; ses için kendi eşlememiz.
		$uzanti = strtolower( pathinfo( (string) $file_name, PATHINFO_EXTENSION ) );
		if ( isset( self::AUDIO_BY_EXT[ $uzanti ] ) ) {
			return self::AUDIO_BY_EXT[ $uzanti ];
		}

		$tur = wp_check_filetype( $file_name );
		return $tur['type'] ? $tur['type'] : 'application/octet-stream';
	}
}
