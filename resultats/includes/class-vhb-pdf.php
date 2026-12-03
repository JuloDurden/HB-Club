<?php
/**
 * Lecteur PDF minimal pour les feuilles de match FDME : texte positionné.
 *
 * Les FDME sont chiffrées (AES-256, révision 5 ou 6) avec un mot de passe
 * utilisateur vide, et écrites en Helvetica (WinAnsi) : pas besoin d'une
 * bibliothèque complète. Pour chaque page : liste d'éléments
 * array( 'x' => float, 'y' => float, 't' => texte UTF-8 ), y croissant vers le bas.
 */

defined( 'ABSPATH' ) || exit;

class VHB_Pdf {

	/** @var string */
	private $raw;
	/** @var string|null clé de déchiffrement du fichier, null si non chiffré */
	private $key = null;
	/** @var array<int,array{dict:string,stream:?string}> */
	private $objs = array();

	/**
	 * @param string $raw contenu du fichier PDF
	 * @throws RuntimeException fichier illisible ou chiffrement non pris en charge
	 */
	public function __construct( $raw ) {
		if ( ! is_string( $raw ) || '%PDF' !== substr( $raw, 0, 4 ) ) {
			throw new RuntimeException( 'Ce fichier n\'est pas un PDF.' );
		}
		$this->raw = $raw;
		$this->index();
		$this->encryption();
	}

	/** Repère les objets « n g obj … endobj » (le dernier l'emporte, comme une mise à jour incrémentale). */
	private function index() {
		if ( ! preg_match_all( '/(\d+)\s+(\d+)\s+obj\b/', $this->raw, $m, PREG_OFFSET_CAPTURE ) ) {
			throw new RuntimeException( 'PDF sans objet lisible.' );
		}
		$n = count( $m[0] );
		for ( $i = 0; $i < $n; $i++ ) {
			$num   = (int) $m[1][ $i ][0];
			$start = $m[0][ $i ][1] + strlen( $m[0][ $i ][0] );
			$end   = strpos( $this->raw, 'endobj', $start );
			if ( false === $end ) {
				continue;
			}
			$body   = substr( $this->raw, $start, $end - $start );
			$stream = null;
			$sp     = strpos( $body, 'stream' );
			$dict   = $body;
			if ( false !== $sp ) {
				$dict = substr( $body, 0, $sp );
				$data = substr( $body, $sp + 6 );
				$data = preg_replace( '/^\r?\n/', '', $data );
				$len  = preg_match( '#/Length\s+(\d+)(?!\s+\d+\s+R)#', $dict, $lm ) ? (int) $lm[1] : -1;
				if ( $len >= 0 && $len <= strlen( $data ) ) {
					$stream = substr( $data, 0, $len );
				} else {
					$e      = strrpos( $data, 'endstream' );
					$stream = false !== $e ? rtrim( substr( $data, 0, $e ), "\r\n" ) : $data;
				}
			}
			$this->objs[ $num ] = array(
				'dict'   => $dict,
				'stream' => $stream,
			);
		}
	}

	/** Chaîne PDF d'un dictionnaire : hexadécimale <…> ou littérale (…). */
	private static function dict_string( $dict, $key ) {
		if ( preg_match( '#/' . $key . '\s*<([0-9A-Fa-f\s]*)>#', $dict, $m ) ) {
			return (string) hex2bin( preg_replace( '/\s+/', '', $m[1] ) );
		}
		if ( preg_match( '#/' . $key . '\s*\(#', $dict, $m, PREG_OFFSET_CAPTURE ) ) {
			$p = $m[0][1] + strlen( $m[0][0] ) - 1;
			return self::literal( $dict, $p );
		}
		return '';
	}

	private function encryption() {
		if ( ! preg_match( '#/Encrypt\s+(\d+)\s+\d+\s+R#', $this->raw, $m ) ) {
			return;
		}
		$dict = '';
		foreach ( $this->objs as $o ) {
			if ( preg_match( '#/Filter\s*/Standard#', $o['dict'] ) ) {
				$dict = $o['dict'];
			}
		}
		if ( '' === $dict ) {
			throw new RuntimeException( 'Chiffrement du PDF introuvable.' );
		}
		$r = preg_match( '#/R\s+(\d+)#', $dict, $rm ) ? (int) $rm[1] : 0;
		if ( 5 !== $r ) {
			if ( 6 !== $r ) {
				throw new RuntimeException( 'Chiffrement PDF non pris en charge (révision ' . $r . ').' );
			}
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			throw new RuntimeException( 'L\'extension PHP OpenSSL est nécessaire pour lire les feuilles de match.' );
		}
		$u  = self::dict_string( $dict, 'U' );
		$ue = self::dict_string( $dict, 'UE' );
		if ( strlen( $u ) < 48 || strlen( $ue ) < 32 ) {
			throw new RuntimeException( 'Chiffrement du PDF incomplet.' );
		}
		$pw   = ''; // mot de passe utilisateur vide
		$salt = substr( $u, 32, 8 );
		$ksal = substr( $u, 40, 8 );
		if ( 5 === $r ) {
			if ( hash( 'sha256', $pw . $salt, true ) !== substr( $u, 0, 32 ) ) {
				throw new RuntimeException( 'Ce PDF est protégé par un mot de passe.' );
			}
			$ik = hash( 'sha256', $pw . $ksal, true );
		} else {
			if ( self::hash6( $pw, $salt, '' ) !== substr( $u, 0, 32 ) ) {
				throw new RuntimeException( 'Ce PDF est protégé par un mot de passe.' );
			}
			$ik = self::hash6( $pw, $ksal, '' );
		}
		$key = openssl_decrypt( substr( $ue, 0, 32 ), 'aes-256-cbc', $ik, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat( "\0", 16 ) );
		if ( false === $key || 32 !== strlen( $key ) ) {
			throw new RuntimeException( 'Déchiffrement du PDF impossible.' );
		}
		$this->key = $key;
	}

	/** Algorithme 2.B (PDF 2.0, révision 6). */
	private static function hash6( $pw, $salt, $udata ) {
		$k = hash( 'sha256', $pw . $salt . $udata, true );
		for ( $i = 0; ; $i++ ) {
			$k1 = str_repeat( $pw . $k . $udata, 64 );
			$e  = openssl_encrypt( $k1, 'aes-128-cbc', substr( $k, 0, 16 ), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr( $k, 16, 16 ) );
			$s  = 0;
			for ( $j = 0; $j < 16; $j++ ) {
				$s += ord( $e[ $j ] );
			}
			$algo = array( 'sha256', 'sha384', 'sha512' )[ $s % 3 ];
			$k    = hash( $algo, $e, true );
			if ( $i >= 63 ) {
				if ( ord( substr( $e, -1 ) ) <= $i - 32 ) {
					break;
				}
			}
		}
		return substr( $k, 0, 32 );
	}

	/** Contenu décodé d'un flux (déchiffré puis décompressé). */
	private function stream( $num ) {
		if ( ! isset( $this->objs[ $num ] ) || null === $this->objs[ $num ]['stream'] ) {
			return '';
		}
		$o = $this->objs[ $num ];
		$s = $o['stream'];
		if ( null !== $this->key ) {
			if ( strlen( $s ) < 32 ) {
				return '';
			}
			$s = openssl_decrypt( substr( $s, 16 ), 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, substr( $s, 0, 16 ) );
			if ( false === $s ) {
				return '';
			}
		}
		if ( preg_match( '#/FlateDecode#', $o['dict'] ) ) {
			$d = @gzuncompress( $s ); // phpcs:ignore
			if ( false === $d ) {
				$d = @gzinflate( substr( $s, 2 ) ); // phpcs:ignore
			}
			$s = false === $d ? '' : $d;
		}
		return $s;
	}

	/** Numéros des objets page, dans l'ordre du document. */
	private function pages() {
		$root = preg_match( '#/Root\s+(\d+)\s+\d+\s+R#', $this->raw, $m ) ? (int) $m[1] : 0;
		$top  = ( $root && isset( $this->objs[ $root ] ) && preg_match( '#/Pages\s+(\d+)\s+\d+\s+R#', $this->objs[ $root ]['dict'], $pm ) ) ? (int) $pm[1] : 0;
		$out  = array();
		$walk = function ( $n, $depth ) use ( &$walk, &$out ) {
			if ( $depth > 10 || ! isset( $this->objs[ $n ] ) ) {
				return;
			}
			$d = $this->objs[ $n ]['dict'];
			if ( preg_match( '#/Kids\s*\[([^\]]*)\]#', $d, $km ) ) {
				preg_match_all( '#(\d+)\s+\d+\s+R#', $km[1], $kids );
				foreach ( $kids[1] as $k ) {
					$walk( (int) $k, $depth + 1 );
				}
			} elseif ( preg_match( '#/Type\s*/Page\b#', $d ) ) {
				$out[] = $n;
			}
		};
		if ( $top ) {
			$walk( $top, 0 );
		}
		if ( ! $out ) {
			foreach ( $this->objs as $n => $o ) {
				if ( preg_match( '#/Type\s*/Page\b#', $o['dict'] ) ) {
					$out[] = $n;
				}
			}
		}
		return $out;
	}

	/**
	 * Texte de chaque page.
	 *
	 * @return array<int,array<int,array{x:float,y:float,t:string}>>
	 */
	public function text() {
		$out = array();
		foreach ( $this->pages() as $p ) {
			$d = $this->objs[ $p ]['dict'];
			$c = '';
			if ( preg_match( '#/Contents\s*\[([^\]]*)\]#', $d, $cm ) ) {
				preg_match_all( '#(\d+)\s+\d+\s+R#', $cm[1], $refs );
				foreach ( $refs[1] as $r ) {
					$c .= $this->stream( (int) $r ) . "\n";
				}
			} elseif ( preg_match( '#/Contents\s+(\d+)\s+\d+\s+R#', $d, $cm ) ) {
				$c = $this->stream( (int) $cm[1] );
			}
			$h = preg_match( '#/MediaBox\s*\[\s*[-0-9.]+\s+[-0-9.]+\s+[-0-9.]+\s+([-0-9.]+)\s*\]#', $d, $mb ) ? (float) $mb[1] : 842.0;
			$out[] = self::interpret( $c, $h );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Réécriture : feuille anonymisée                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Nouveau PDF, non chiffré, dont chaque texte affiché (opérateurs Tj et TJ des pages)
	 * passe par $filtre (texte UTF-8 → texte UTF-8). Les autres objets sont recopiés.
	 *
	 * @param callable $filtre function( string $texte ) : string
	 * @return string contenu du nouveau PDF
	 * @throws RuntimeException structure non prise en charge (objets compressés, flux illisible)
	 */
	public function reecrire( callable $filtre ) {
		if ( preg_match( '#/Type\s*/ObjStm#', $this->raw ) ) {
			throw new RuntimeException( 'PDF à objets compressés : réécriture non prise en charge.' );
		}
		$chiffre = preg_match( '#/Encrypt\s+(\d+)\s+\d+\s+R#', $this->raw, $em ) ? (int) $em[1] : 0;
		$root    = preg_match_all( '#/Root\s+(\d+)\s+(\d+)\s+R#', $this->raw, $rm ) ? end( $rm[1] ) . ' ' . end( $rm[2] ) . ' R' : '';
		$info    = preg_match_all( '#/Info\s+(\d+)\s+(\d+)\s+R#', $this->raw, $im ) ? end( $im[1] ) . ' ' . end( $im[2] ) . ' R' : '';
		if ( '' === $root ) {
			throw new RuntimeException( 'PDF sans catalogue.' );
		}
		$id = preg_match_all( '#/ID\s*\[\s*(<[0-9A-Fa-f\s]*>)\s*(<[0-9A-Fa-f\s]*>)\s*\]#', $this->raw, $idm ) ? '[' . end( $idm[1] ) . ' ' . end( $idm[2] ) . ']' : '';
		$metadata_en_clair = (bool) preg_match( '#/EncryptMetadata\s+false#', $this->raw );

		// Flux de contenu des pages : ceux dont on réécrit le texte.
		$contenus = array();
		foreach ( $this->pages() as $pg ) {
			$d = $this->objs[ $pg ]['dict'];
			if ( preg_match( '#/Contents\s*\[([^\]]*)\]#', $d, $cm ) ) {
				preg_match_all( '#(\d+)\s+\d+\s+R#', $cm[1], $refs );
				foreach ( $refs[1] as $r ) {
					$contenus[ (int) $r ] = true;
				}
			} elseif ( preg_match( '#/Contents\s+(\d+)\s+\d+\s+R#', $d, $cm ) ) {
				$contenus[ (int) $cm[1] ] = true;
			}
		}
		if ( ! $contenus ) {
			throw new RuntimeException( 'PDF sans contenu de page.' );
		}

		$out     = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		ksort( $this->objs );
		foreach ( $this->objs as $num => $o ) {
			if ( $num === $chiffre || preg_match( '#/Type\s*/XRef#', $o['dict'] ) ) {
				continue;
			}
			$dict = null !== $this->key ? $this->dechiffrer_chaines( $o['dict'] ) : $o['dict'];
			$data = null;
			if ( null !== $o['stream'] ) {
				$brut = $o['stream'];
				if ( null !== $this->key && ! ( $metadata_en_clair && preg_match( '#/Type\s*/Metadata#', $o['dict'] ) ) ) {
					$brut = strlen( $brut ) >= 32 ? openssl_decrypt( substr( $brut, 16 ), 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, substr( $brut, 0, 16 ) ) : '';
					if ( false === $brut ) {
						throw new RuntimeException( 'Flux ' . $num . ' indéchiffrable.' );
					}
				}
				if ( isset( $contenus[ $num ] ) ) {
					$c = $this->stream( $num );
					if ( '' === $c ) {
						throw new RuntimeException( 'Contenu de page ' . $num . ' illisible.' );
					}
					$brut = gzcompress( self::filtrer_contenu( $c, $filtre ) );
					$dict = preg_replace( '#/Filter\s*(/\w+|\[[^\]]*\])#', '', $dict );
					$dict = preg_replace( '#/DecodeParms\s*(<<.*?>>|\[[^\]]*\])#s', '', $dict );
					$dict = preg_replace( '#>>\s*$#', ' /Filter /FlateDecode >>', rtrim( $dict ) );
				}
				$data = $brut;
				$dict = preg_replace( '#/Length\s+\d+(\s+\d+\s+R)?#', '/Length ' . strlen( $data ), $dict, 1 );
			}
			$offsets[ $num ] = strlen( $out );
			$out            .= $num . " 0 obj\n" . trim( $dict ) . "\n";
			if ( null !== $data ) {
				$out .= "stream\n" . $data . "\nendstream\n";
			}
			$out .= "endobj\n";
		}
		$taille = max( array_keys( $offsets ) ) + 1;
		$xref   = strlen( $out );
		$out   .= "xref\n0 " . $taille . "\n0000000000 65535 f \n";
		for ( $i = 1; $i < $taille; $i++ ) {
			$out .= isset( $offsets[ $i ] ) ? sprintf( "%010d 00000 n \n", $offsets[ $i ] ) : "0000000000 65535 f \n";
		}
		$out .= "trailer\n<< /Size " . $taille . ' /Root ' . $root . ( '' !== $info ? ' /Info ' . $info : '' ) . ( '' !== $id ? ' /ID ' . $id : '' ) . " >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $out;
	}

	/** Chaînes d'un dictionnaire chiffré, réécrites en clair (hexadécimal). */
	private function dechiffrer_chaines( $d ) {
		$out = '';
		$n   = strlen( $d );
		for ( $p = 0; $p < $n; ) {
			$ch = $d[ $p ];
			if ( '(' === $ch ) {
				$out .= '<' . bin2hex( $this->dechiffrer( self::literal( $d, $p ) ) ) . '>';
				continue;
			}
			if ( '<' === $ch && '<' !== ( $d[ $p + 1 ] ?? '' ) && '<' !== ( $d[ $p - 1 ] ?? '' ) ) {
				$e = strpos( $d, '>', $p );
				if ( false === $e ) {
					break;
				}
				$hex  = preg_replace( '/[^0-9A-Fa-f]/', '', substr( $d, $p + 1, $e - $p - 1 ) );
				$out .= '<' . bin2hex( $this->dechiffrer( (string) hex2bin( strlen( $hex ) % 2 ? $hex . '0' : $hex ) ) ) . '>';
				$p    = $e + 1;
				continue;
			}
			$out .= $ch;
			++$p;
		}
		return $out;
	}

	private function dechiffrer( $s ) {
		if ( strlen( $s ) < 32 ) {
			return '';
		}
		$c = openssl_decrypt( substr( $s, 16 ), 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, substr( $s, 0, 16 ) );
		return false === $c ? '' : $c;
	}

	/** Réécrit les textes Tj / TJ d'un flux de contenu. */
	private static function filtrer_contenu( $c, callable $filtre ) {
		$out  = '';
		$last = 0;
		$n    = strlen( $c );
		$op   = function ( &$p ) use ( $c, $n ) {
			while ( $p < $n && false !== strpos( " \t\r\n\f\0", $c[ $p ] ) ) {
				++$p;
			}
			$d = $p;
			while ( $p < $n && preg_match( '/[A-Za-z\'"*]/', $c[ $p ] ) ) {
				++$p;
			}
			return substr( $c, $d, $p - $d );
		};
		for ( $p = 0; $p < $n; ) {
			$ch = $c[ $p ];
			if ( '%' === $ch ) {
				$e = strcspn( $c, "\r\n", $p );
				$p += $e;
				continue;
			}
			if ( 'B' === $ch && 'BI' === substr( $c, $p, 2 ) && ( 0 === $p || ctype_space( $c[ $p - 1 ] ) ) ) {
				// image en ligne : données binaires jusqu'à EI
				if ( preg_match( '/\sEI(\s|$)/', $c, $em, PREG_OFFSET_CAPTURE, $p ) ) {
					$p = $em[0][1] + 3;
					continue;
				}
				break;
			}
			if ( '(' === $ch || '[' === $ch ) {
				$debut = $p;
				$texte = '';
				if ( '(' === $ch ) {
					$texte = self::literal( $c, $p );
				} else {
					++$p;
					while ( $p < $n && ']' !== $c[ $p ] ) {
						if ( '(' === $c[ $p ] ) {
							$texte .= self::literal( $c, $p );
						} elseif ( '<' === $c[ $p ] ) {
							$e      = strpos( $c, '>', $p );
							$e      = false === $e ? $n : $e;
							$texte .= (string) hex2bin( preg_replace( '/[^0-9A-Fa-f]/', '', substr( $c, $p + 1, $e - $p - 1 ) ) );
							$p      = $e + 1;
						} else {
							++$p;
						}
					}
					++$p;
				}
				$q  = $p;
				$o  = $op( $q );
				if ( ( '(' === $ch && 'Tj' === $o ) || ( '[' === $ch && 'TJ' === $o ) ) {
					$u = self::utf8( $texte );
					$v = (string) call_user_func( $filtre, $u );
					if ( $v !== $u ) {
						$w    = self::winansi( $v );
						$out .= substr( $c, $last, $debut - $last ) . '(' . strtr( $w, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r', "\n" => '\\n' ) ) . ') Tj';
						$last = $q;
					}
					$p = $q;
				}
				continue;
			}
			++$p;
		}
		return $out . substr( $c, $last );
	}

	private static function winansi( $s ) {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' );
		}
		return (string) iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $s );
	}

	/** Chaîne littérale à partir de la parenthèse ouvrante en $p ; $p avance après la fermante. */
	private static function literal( $s, &$p ) {
		$out   = '';
		$depth = 0;
		$n     = strlen( $s );
		for ( ++$p; $p < $n; $p++ ) {
			$ch = $s[ $p ];
			if ( '\\' === $ch ) {
				$nx = $s[ ++$p ] ?? '';
				$map = array( 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c" );
				if ( isset( $map[ $nx ] ) ) {
					$out .= $map[ $nx ];
				} elseif ( ctype_digit( $nx ) ) {
					$oct = $nx;
					while ( strlen( $oct ) < 3 && isset( $s[ $p + 1 ] ) && ctype_digit( $s[ $p + 1 ] ) ) {
						$oct .= $s[ ++$p ];
					}
					$out .= chr( octdec( $oct ) & 255 );
				} elseif ( "\r" === $nx || "\n" === $nx ) {
					if ( "\r" === $nx && "\n" === ( $s[ $p + 1 ] ?? '' ) ) {
						++$p;
					}
				} else {
					$out .= $nx;
				}
				continue;
			}
			if ( '(' === $ch ) {
				++$depth;
			} elseif ( ')' === $ch ) {
				if ( 0 === $depth ) {
					++$p;
					return $out;
				}
				--$depth;
			}
			$out .= $ch;
		}
		return $out;
	}

	private static function mul( array $a, array $b ) {
		return array(
			$a[0] * $b[0] + $a[1] * $b[2],
			$a[0] * $b[1] + $a[1] * $b[3],
			$a[2] * $b[0] + $a[3] * $b[2],
			$a[2] * $b[1] + $a[3] * $b[3],
			$a[4] * $b[0] + $a[5] * $b[2] + $b[4],
			$a[4] * $b[1] + $a[5] * $b[3] + $b[5],
		);
	}

	private static function utf8( $s ) {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return mb_convert_encoding( $s, 'UTF-8', 'Windows-1252' );
		}
		return utf8_encode( $s ); // phpcs:ignore
	}

	/** Interprète un flux de contenu : positions des textes affichés. */
	private static function interpret( $c, $page_h ) {
		$items = array();
		$ctm   = array( 1, 0, 0, 1, 0, 0 );
		$stack = array();
		$tm    = array( 1, 0, 0, 1, 0, 0 );
		$tlm   = $tm;
		$lead  = 0.0;
		$ops   = array();
		$n     = strlen( $c );
		$p     = 0;
		$show  = function ( $txt ) use ( &$items, &$tm, &$ctm, $page_h ) {
			$m = self::mul( $tm, $ctm );
			$t = trim( self::utf8( $txt ) );
			if ( '' !== $t ) {
				$items[] = array(
					'x' => round( $m[4], 1 ),
					'y' => round( $page_h - $m[5], 1 ),
					't' => $t,
				);
			}
		};
		while ( $p < $n ) {
			$ch = $c[ $p ];
			if ( ctype_space( $ch ) ) {
				++$p;
				continue;
			}
			if ( '%' === $ch ) {
				$e = strpos( $c, "\n", $p );
				$p = false === $e ? $n : $e + 1;
				continue;
			}
			if ( '(' === $ch ) {
				$ops[] = array( 's', self::literal( $c, $p ) );
				continue;
			}
			if ( '<' === $ch ) {
				if ( '<' === ( $c[ $p + 1 ] ?? '' ) ) {
					$e   = strpos( $c, '>>', $p );
					$p   = false === $e ? $n : $e + 2;
					$ops = array();
					continue;
				}
				$e     = strpos( $c, '>', $p );
				$hex   = preg_replace( '/[^0-9A-Fa-f]/', '', substr( $c, $p + 1, ( false === $e ? $n : $e ) - $p - 1 ) );
				$hex  .= ( strlen( $hex ) % 2 ) ? '0' : '';
				$ops[] = array( 's', (string) hex2bin( $hex ) );
				$p     = false === $e ? $n : $e + 1;
				continue;
			}
			if ( '[' === $ch ) {
				$ops[] = array( '[', null );
				++$p;
				continue;
			}
			if ( ']' === $ch ) {
				$arr = array();
				while ( $ops ) {
					$o = array_pop( $ops );
					if ( '[' === $o[0] ) {
						break;
					}
					array_unshift( $arr, $o );
				}
				$ops[] = array( 'a', $arr );
				++$p;
				continue;
			}
			if ( '/' === $ch ) {
				preg_match( '#/[^\s/\[\]()<>{}%]*#A', $c, $mm, 0, $p );
				$ops[] = array( 'n', $mm[0] );
				$p    += strlen( $mm[0] );
				continue;
			}
			if ( preg_match( '#[+-]?(?:\d+\.?\d*|\.\d+)#A', $c, $mm, 0, $p ) ) {
				$ops[] = array( 'f', (float) $mm[0] );
				$p    += strlen( $mm[0] );
				continue;
			}
			if ( ! preg_match( '#[A-Za-z\'"*]+#A', $c, $mm, 0, $p ) ) {
				++$p;
				continue;
			}
			$op = $mm[0];
			$p += strlen( $op );
			$f  = array();
			foreach ( $ops as $o ) {
				if ( 'f' === $o[0] ) {
					$f[] = $o[1];
				}
			}
			switch ( $op ) {
				case 'q':
					$stack[] = $ctm;
					break;
				case 'Q':
					if ( $stack ) {
						$ctm = array_pop( $stack );
					}
					break;
				case 'cm':
					if ( count( $f ) >= 6 ) {
						$ctm = self::mul( array_slice( $f, -6 ), $ctm );
					}
					break;
				case 'BT':
					$tm  = array( 1, 0, 0, 1, 0, 0 );
					$tlm = $tm;
					break;
				case 'Tm':
					if ( count( $f ) >= 6 ) {
						$tm  = array_slice( $f, -6 );
						$tlm = $tm;
					}
					break;
				case 'TD':
					if ( count( $f ) >= 2 ) {
						$lead = -end( $f );
					}
					// même déplacement que Td
				case 'Td':
					if ( count( $f ) >= 2 ) {
						$tx  = $f[ count( $f ) - 2 ];
						$ty  = $f[ count( $f ) - 1 ];
						$tlm = self::mul( array( 1, 0, 0, 1, $tx, $ty ), $tlm );
						$tm  = $tlm;
					}
					break;
				case 'TL':
					if ( $f ) {
						$lead = end( $f );
					}
					break;
				case 'T*':
					$tlm = self::mul( array( 1, 0, 0, 1, 0, -$lead ), $tlm );
					$tm  = $tlm;
					break;
				case 'Tj':
				case "'":
				case '"':
					if ( "'" === $op || '"' === $op ) {
						$tlm = self::mul( array( 1, 0, 0, 1, 0, -$lead ), $tlm );
						$tm  = $tlm;
					}
					foreach ( array_reverse( $ops ) as $o ) {
						if ( 's' === $o[0] ) {
							$show( $o[1] );
							break;
						}
					}
					break;
				case 'TJ':
					foreach ( array_reverse( $ops ) as $o ) {
						if ( 'a' === $o[0] ) {
							$txt = '';
							foreach ( $o[1] as $el ) {
								if ( 's' === $el[0] ) {
									$txt .= $el[1];
								} elseif ( 'f' === $el[0] && $el[1] < -200 ) {
									$txt .= ' ';
								}
							}
							$show( $txt );
							break;
						}
					}
					break;
			}
			$ops = array();
		}
		return $items;
	}
}
