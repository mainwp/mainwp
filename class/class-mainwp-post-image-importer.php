<?php
/**
 * Import image references in post content.
 *
 * @package MainWP\Dashboard
 */

namespace MainWP\Dashboard;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Scope media replacements to the URL being imported. Post content can come from a remote author.
 */
final class MainWP_Post_Image_Importer {

    /**
     * Source uploads URL, including the trailing slash.
     *
     * @var string
     */
    private $base_url = '';

    /**
     * Downloads an image and returns the local attachment data.
     *
     * @var callable
     */
    private $upload;

    /**
     * Download results shared by the ordinary and advanced passes of a single import.
     *
     * @var array
     */
    private $downloads;

    /**
     * Configure the source and the attachment importer for this post.
     *
     * @param array    $upload_dir Source uploads directory.
     * @param callable $upload     Existing attachment importer.
     * @param array    $downloads  Per-import download cache.
     */
    public function __construct( $upload_dir, $upload, &$downloads ) {
        if ( self::is_media_url( $upload_dir['baseurl'] ?? '' ) ) {
            $this->base_url = trailingslashit( $upload_dir['baseurl'] );
        }
        $this->upload    = $upload;
        $this->downloads =& $downloads;
    }

    /**
     * Accept absolute HTTP(S) media URLs without markup, credentials, or query strings.
     * WordPress applies its HTTP request checks when the attachment importer downloads the file.
     *
     * @param string $url URL to check.
     * @return bool
     */
    private static function is_media_url( $url ) {
        if ( ! is_string( $url ) || ! preg_match( '#\Ahttps?://[a-z0-9\p{L}\p{M}\p{N}._~:/%+@,\[\]-]+\z#iu', $url ) ) {
            return false;
        }
        $parts = wp_parse_url( $url );
        return ! empty( $parts['host'] ) && ! isset( $parts['user'] );
    }

    /**
     * Return the original upload URL for a source image, or an empty string for other content.
     *
     * @param mixed $url       Image URL.
     * @param bool  $full_size Resolve a WordPress thumbnail to the original image.
     * @return string
     */
    private function source_url( $url, $full_size ) {
        if ( '' === $this->base_url || ! is_string( $url ) || 0 !== strpos( $url, $this->base_url ) ) {
            return '';
        }
        $path = substr( $url, strlen( $this->base_url ) );
        if ( ! preg_match( '#\A[a-z0-9\p{L}\p{M}\p{N}._~/%+@,-]+\.(?:png|gif|jpe?g)\z#iu', $path ) ) {
            return '';
        }
        $decoded = rawurldecode( $path );
        if ( false !== strpos( $decoded, '\\' ) || preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $decoded ) ) {
            return '';
        }
        return $full_size ? preg_replace( '#-\d+x\d+(?=\.[^.\/]+\z)#i', '', $url ) : $url;
    }

    /**
     * Import a validated source once. A failed import preserves the original reference.
     *
     * @param string $url       Source URL.
     * @param bool   $full_size Whether to import the full-size original.
     * @param bool   $withslashes Whether the source uses JSON slash escaping.
     * @return string
     */
    private function import_url( $url, $full_size = true, $withslashes = false ) {
        $plain  = $withslashes && is_string( $url ) ? str_replace( '\/', '/', $url ) : $url;
        $source = $this->source_url( $plain, $full_size );
        if ( '' === $source ) {
            return $url;
        }
        if ( ! array_key_exists( $source, $this->downloads ) ) {
            try {
                $uploaded                   = call_user_func( $this->upload, $source );
                $this->downloads[ $source ] = is_array( $uploaded ) ? $uploaded : null;
            } catch ( \Exception $e ) {
                $this->downloads[ $source ] = null;
            }
        }
        $local_url = $this->downloads[ $source ]['url'] ?? '';
        if ( ! self::is_media_url( $local_url ) ) {
            return $url;
        }
        return $local_url;
    }

    /**
     * Import actual image sources, then update their links and responsive candidates.
     *
     * @param string $content   Post content.
     * @param bool   $full_size Whether to resolve thumbnails and related references.
     * @param bool   $withslashes Whether source URLs use JSON slash escaping.
     * @return string
     */
    public function rewrite_html( $content, $full_size = true, $withslashes = false ) {
        if ( '' === $this->base_url ) {
            return $content;
        }
        $tags = new \WP_HTML_Tag_Processor( $content );
        while ( $tags->next_tag( 'IMG' ) ) {
            $src   = $tags->get_attribute( 'src' );
            $local = $this->import_url( $src, $full_size, $withslashes );
            if ( $local !== $src ) {
                $tags->set_attribute( 'src', $local );
            }
        }
        $content = $tags->get_updated_html();
        if ( ! $full_size || empty( $this->downloads ) ) {
            return $content;
        }

        $tags = new \WP_HTML_Tag_Processor( $content );
        while ( $tags->next_tag() ) {
            $tag = $tags->get_tag();
            if ( 'A' === $tag ) {
                $href   = $tags->get_attribute( 'href' );
                $plain  = $withslashes && is_string( $href ) ? str_replace( '\/', '/', $href ) : $href;
                $source = $this->source_url( $plain, true );
                $local  = $this->downloads[ $source ]['url'] ?? '';
                if ( self::is_media_url( $local ) && $href !== $local ) {
                    $tags->set_attribute( 'href', $local );
                }
            } elseif ( 'IMG' === $tag || 'SOURCE' === $tag ) {
                $srcset = $tags->get_attribute( 'srcset' );
                if ( is_string( $srcset ) ) {
                    $updated = preg_replace_callback(
                        '/(^|,)(\s*)([^\s,]+)/',
                        function ( $parts ) use ( $withslashes ) {
                            return $this->rewrite_candidate( $parts, $withslashes );
                        },
                        $srcset
                    );
                    if ( is_string( $updated ) && $updated !== $srcset ) {
                        $tags->set_attribute( 'srcset', $updated );
                    }
                }
            }
        }
        return $tags->get_updated_html();
    }

    /**
     * Point a responsive candidate at its corresponding local attachment size when available.
     *
     * @param array $parts Candidate URL and its leading separator.
     * @param bool  $withslashes Whether the candidate uses JSON slash escaping.
     * @return string
     */
    private function rewrite_candidate( $parts, $withslashes ) {
        $url    = $withslashes ? str_replace( '\/', '/', $parts[3] ) : $parts[3];
        $source = $this->source_url( $url, true );
        $local  = $this->downloads[ $source ]['url'] ?? '';
        if ( ! self::is_media_url( $local ) ) {
            return $parts[0];
        }
        if ( $source !== $url && preg_match( '/-(\d+)x(\d+)(?=\.[^.\/]+\z)/', $url, $size ) ) {
            $attachment_id = $this->downloads[ $source ]['id'] ?? 0;
            $metadata      = wp_get_attachment_metadata( $attachment_id );
            foreach ( $metadata['sizes'] ?? array() as $variant ) {
                if ( (int) $variant['width'] === (int) $size[1] && (int) $variant['height'] === (int) $size[2] ) {
                    $local_variant = dirname( $local ) . '/' . $variant['file'];
                    return self::is_media_url( $local_variant ) ? $parts[1] . $parts[2] . $local_variant : $parts[0];
                }
            }
            return $parts[0];
        }
        return $parts[1] . $parts[2] . $local;
    }

    /**
     * Advanced content can store an image as a quoted block value, CSS url(), or bare URL.
     * Match a complete URL token and leave its delimiters in place. JSON-escaped sources are supported.
     *
     * @param string $content     Post content.
     * @param bool   $withslashes Whether source URLs contain JSON-escaped slashes.
     * @return string
     */
    public function rewrite_advanced( $content, $withslashes ) {
        if ( '' === $this->base_url ) {
            return $content;
        }
        $prefix = $withslashes ? str_replace( '/', '\\/', $this->base_url ) : $this->base_url;
        $slash  = $withslashes ? preg_quote( '\\/', '#' ) : '/';
        $url    = preg_quote( $prefix, '#' ) . '(?:[a-z0-9._~%+@,\x80-\xff-]|' . $slash . ')+\.(?:png|gif|jpe?g)';
        // Match only the URL. Its closing delimiter must correspond to the opening delimiter.
        $pattern = '#(?:' . implode(
            '|',
            array(
                '(?<=")' . $url . '(?=")',
                "(?<=')" . $url . "(?=')",
                '\burl\(\s*\K' . $url . '(?=\s*\))',
                '\A' . $url . '\z',
            )
        ) . ')#i';
        $replace = function ( $value ) use ( $pattern, $withslashes ) {
            $updated = preg_replace_callback(
                $pattern,
                function ( $parts ) use ( $withslashes ) {
                    return $this->import_url( $parts[0], true, $withslashes );
                },
                $value
            );
            return is_string( $updated ) ? $updated : $value;
        };

        if ( false === strpos( $content, '<' ) ) {
            // Standalone media, structured builder data and CSS values are also valid inputs.
            if ( preg_match( '/^\s*(?:\{|\[\s*[\[{"]|url\(|[a-z-]+\s*:[^;\r\n]*\burl\()/i', $content ) ) {
                return $replace( $content );
            }
            return $this->import_url( $content, true, $withslashes );
        }

        $content = $this->rewrite_html( $content, true, $withslashes );

        // Page builders can keep media in inline styles or in data attributes.
        $tags = new \WP_HTML_Tag_Processor( $content );
        while ( $tags->next_tag() ) {
            $attributes   = $tags->get_attribute_names_with_prefix( 'data-' ) ?? array();
            $attributes[] = 'style';
            if ( 'VIDEO' === $tags->get_tag() ) {
                $attributes[] = 'poster';
            }
            foreach ( $attributes as $name ) {
                $value = $tags->get_attribute( $name );
                if ( ! is_string( $value ) || false === strpos( $value, $prefix ) ) {
                    continue;
                }
                if ( 'style' === $name || 'poster' === $name || preg_match( '/(?:src|image|background|bg|poster|url)$/i', $name ) || preg_match( '/^\s*[\[{]/', $value ) ) {
                    $updated = $replace( $value );
                    if ( $updated !== $value ) {
                        $tags->set_attribute( $name, $updated );
                    }
                }
            }
        }
        $content = $tags->get_updated_html();

        // Block comments and stylesheet text are separate tokens. Keep all intervening prose verbatim.
        $tokens = wp_html_split( $content );
        if ( ! is_array( $tokens ) ) {
            return $content;
        }
        $in_style = false;
        foreach ( $tokens as $index => $token ) {
            if ( 0 === $index % 2 ) {
                if ( $in_style ) {
                    $tokens[ $index ] = $replace( $token );
                }
            } elseif ( preg_match( '/^<!--\s+wp:[a-z0-9_\/-]+\s+\{/i', $token ) ) {
                $tokens[ $index ] = $replace( $token );
            } elseif ( preg_match( '#^<(/?)style(?:\s|>)#i', $token, $style ) ) {
                $in_style = '' === $style[1];
            }
        }
        return implode( '', $tokens );
    }
}
