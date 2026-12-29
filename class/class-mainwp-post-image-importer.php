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
     * Accept only complete image URLs inside the source uploads directory.
     *
     * @param mixed $url Candidate URL.
     * @return string
     */
    private function source_url( $url ) {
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
        return $url;
    }

    /**
     * Download a validated URL once. Distinguish a failed request from a local save failure.
     *
     * @param string $source Validated source URL.
     * @return string Local URL, or an empty string on failure.
     */
    private function download( $source ) {
        if ( ! array_key_exists( $source, $this->downloads ) ) {
            try {
                $uploaded                   = call_user_func( $this->upload, $source );
                $this->downloads[ $source ] = is_array( $uploaded ) ? $uploaded : null;
            } catch ( \Exception $e ) {
                $this->downloads[ $source ] = false;
            }
        }
        $local = $this->downloads[ $source ]['url'] ?? '';
        return self::is_media_url( $local ) ? $local : '';
    }

    /**
     * Use the other referenced size when a remote file is missing, but never retry a failed local save.
     *
     * @param string $source   Preferred image URL.
     * @param string $fallback Alternate size, when available.
     * @return string
     */
    private function import_source( $source, $fallback ) {
        $local = $this->download( $source );
        if ( '' !== $fallback && $source !== $fallback && false === $this->downloads[ $source ] ) {
            return $this->download( $fallback );
        }
        return $local;
    }

    /**
     * Resolve a URL from an attribute that may use escaped slashes.
     *
     * @param mixed $value Attribute or text value.
     * @param bool  $withslashes Whether slash escaping is allowed.
     * @return string
     */
    private function attribute_source( $value, $withslashes ) {
        return $this->source_url( $withslashes && is_string( $value ) ? str_replace( '\\/', '/', $value ) : $value );
    }

    /**
     * Import images and responsive candidates, then update links to successfully copied files.
     *
     * @param string $content Post HTML.
     * @param bool   $full_size Whether linked thumbnails should resolve to their original.
     * @param bool   $withslashes Whether source URLs use slash escaping.
     * @return string
     */
    public function rewrite_html( $content, $full_size = true, $withslashes = false ) {
        if ( '' === $this->base_url ) {
            return $content;
        }

        $media_urls       = array();
        $failed_originals = array();
        $has_links        = false;
        $anchor           = '';
        $tags             = new \WP_HTML_Tag_Processor( $content );
        while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
            $tag = $tags->get_tag();
            if ( 'A' === $tag ) {
                $anchor    = $tags->is_tag_closer() ? '' : $this->attribute_source( $tags->get_attribute( 'href' ), $withslashes );
                $has_links = $has_links || '' !== $anchor;
            } elseif ( 'IMG' === $tag && ! $tags->is_tag_closer() ) {
                $value = $tags->get_attribute( 'src' );
                $url   = $this->attribute_source( $value, $withslashes );
                if ( '' === $url ) {
                    continue;
                }
                $original = $full_size ? preg_replace( '#-\d+x\d+(?=\.[^.\/]+\z)#', '', $url ) : $url;
                $linked   = $original !== $url && $anchor === $original;
                // A previous local write failure also applies to that attachment's dependent sizes.
                if ( isset( $failed_originals[ $original ] ) ) {
                    continue;
                }
                $local = $linked ? $this->import_source( $original, $url ) : $this->download( $url );
                if ( $linked && null === $this->downloads[ $original ] ) {
                    $failed_originals[ $original ] = true;
                }
                if ( '' !== $local ) {
                    $media_urls[ $url ] = $local;
                    if ( $local !== $value ) {
                        $tags->set_attribute( 'src', $local );
                    }
                    if ( $full_size && '' !== $anchor && $anchor !== $url ) {
                        $this->download( $anchor );
                    }
                }
            }
        }

        $content = $tags->get_updated_html();
        $tags    = new \WP_HTML_Tag_Processor( $content );
        while ( $tags->next_tag() ) {
            $tag = $tags->get_tag();
            if ( 'IMG' !== $tag && 'SOURCE' !== $tag ) {
                continue;
            }
            $srcset = $tags->get_attribute( 'srcset' );
            if ( is_string( $srcset ) ) {
                $updated = $this->rewrite_srcset( $srcset, $withslashes, $full_size, $media_urls );
                if ( $updated !== $srcset ) {
                    $tags->set_attribute( 'srcset', $updated );
                }
            }
        }
        $content = $tags->get_updated_html();
        if ( ! $has_links ) {
            return $content;
        }
        $tags = new \WP_HTML_Tag_Processor( $content );
        while ( $tags->next_tag( 'A' ) ) {
            $value = $tags->get_attribute( 'href' );
            $url   = $this->attribute_source( $value, $withslashes );
            $local = $media_urls[ $url ] ?? ( $this->downloads[ $url ]['url'] ?? '' );
            if ( self::is_media_url( $local ) && $local !== $value ) {
                $tags->set_attribute( 'href', $local );
            }
        }
        return $tags->get_updated_html();
    }

    /**
     * Copy independent candidates and reuse matching sizes of an imported original.
     *
     * @param string $srcset Source attribute.
     * @param bool   $withslashes Whether source URLs use slash escaping.
     * @param bool   $full_size Whether to use generated sizes from an imported original.
     * @param array  $media_urls Successful source-to-local references for the link pass.
     * @return string
     */
    private function rewrite_srcset( $srcset, $withslashes, $full_size, &$media_urls ) {
        // A srcset URL ends at whitespace. A trailing comma also ends a descriptorless candidate.
        $updated = preg_replace_callback(
            '/\G([\s,]*)([^\s,][^\s]*)(?(?<=,)|[^,]*(?:,|$))/',
            function ( $parts ) use ( $withslashes, $full_size, &$media_urls ) {
                $token = rtrim( $parts[2], ',' );
                $url   = $this->attribute_source( $token, $withslashes );
                if ( '' === $url ) {
                    return $parts[0];
                }
                $local = $this->responsive_url( $url, $full_size );
                if ( '' === $local ) {
                    return $parts[0];
                }
                $media_urls[ $url ] = $local;
                return substr_replace( $parts[0], $local, strlen( $parts[1] ), strlen( $token ) );
            },
            $srcset
        );
        return is_string( $updated ) ? $updated : $srcset;
    }

    /**
     * Select the local file matching this candidate's dimensions.
     *
     * @param string $url Validated candidate URL.
     * @param bool   $full_size Whether to use sizes generated for an imported original.
     * @return string
     */
    private function responsive_url( $url, $full_size ) {
        if ( $full_size && ! array_key_exists( $url, $this->downloads ) && preg_match( '/-(\d+)x(\d+)(?=\.[^.\/]+\z)/', $url, $size, PREG_OFFSET_CAPTURE ) ) {
            $original = substr_replace( $url, '', $size[0][1], strlen( $size[0][0] ) );
            if ( array_key_exists( $original, $this->downloads ) && false !== $this->downloads[ $original ] ) {
                $attachment = $this->downloads[ $original ];
                if ( ! self::is_media_url( $attachment['url'] ?? '' ) ) {
                    return '';
                }
                $metadata = wp_get_attachment_metadata( $attachment['id'] ?? 0 );
                foreach ( $metadata['sizes'] ?? array() as $variant ) {
                    if ( (int) $variant['width'] === (int) $size[1][0] && (int) $variant['height'] === (int) $size[2][0] ) {
                        $local = dirname( $attachment['url'] ) . '/' . $variant['file'];
                        return self::is_media_url( $local ) ? $local : '';
                    }
                }
                // The destination may not generate a size that exists on the source site.
            }
        }
        return $this->download( $url );
    }

    /**
     * Replace one complete media value while preserving a failed or unrelated value verbatim.
     *
     * @param string $value Source value.
     * @param bool   $withslashes Whether source URLs use slash escaping.
     * @return string
     */
    private function rewrite_value( $value, $withslashes ) {
        $url = $this->attribute_source( $value, $withslashes );
        if ( '' === $url ) {
            return $value;
        }
        $local = $this->download( $url );
        return '' !== $local ? $local : $value;
    }

    /**
     * Identify builder fields that hold a media URL.
     *
     * @param string $name Attribute or property name.
     * @return bool
     */
    private static function is_media_field( $name ) {
        return is_string( $name ) && (bool) preg_match( '/^(?:(?:images?|gallery|media|background|background[-_]?image|bg|bg[-_]?image|poster|thumbnail|source)(?:[-_]?(?:url|src))?|lazy[-_]?(?:src|image))$/i', $name );
    }

    /**
     * Replace string values of media properties without reserializing unrelated JSON.
     *
     * @param string $json Structured builder or block attributes.
     * @param bool   $withslashes Whether to process slash-escaped URLs.
     * @param bool   $media_context Whether the enclosing block or attribute identifies media.
     * @return string
     */
    private function rewrite_json( $json, $withslashes, $media_context = false ) {
        if ( ! is_array( json_decode( $json, true ) ) ) {
            return $json;
        }

        // Walk validated JSON tokens so the object's role is known without reserializing its prose.
        $contexts = array( $media_context );
        $field    = null;
        $updated  = preg_replace_callback(
            '~"(?:[^"\\\\]++|\\\\.)*+"(?:\s*:)?|[][{},]~s',
            function ( $parts ) use ( &$contexts, &$field, $withslashes ) {
                $token = $parts[0];
                $media = end( $contexts );
                if ( '{' === $token || '[' === $token ) {
                    $contexts[] = null === $field ? $media : self::is_media_field( $field );
                } elseif ( '}' === $token || ']' === $token ) {
                    array_pop( $contexts );
                } elseif ( ':' === substr( $token, -1 ) ) {
                    $field = json_decode( rtrim( substr( $token, 0, -1 ) ) );
                    return $token;
                } elseif ( '"' === $token[0] && ( $withslashes || false === strpos( $token, '\\/' ) ) ) {
                    $value = json_decode( $token );
                    if ( 'style' === $field || ( in_array( $field, array( 'background', 'backgroundImage', 'background-image', 'bg' ), true ) && false !== stripos( $value, 'url(' ) ) ) {
                        $local = $this->rewrite_css( $value, false );
                    } elseif ( self::is_media_field( $field ) || ( $media && in_array( $field, array( null, 'url', 'src' ), true ) ) ) {
                        $local = $this->rewrite_value( $value, false );
                    } else {
                        $local = $value;
                    }
                    if ( $local !== $value ) {
                        $token = wp_json_encode( $local, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
                    }
                }
                $field = null;
                return $token;
            },
            $json
        );
        return is_string( $updated ) ? $updated : $json;
    }

    /**
     * Replace CSS url() arguments only. Skip comments and quoted CSS text.
     *
     * @param string $css CSS declaration or stylesheet.
     * @param bool   $withslashes Whether source URLs use slash escaping.
     * @return string
     */
    private function rewrite_css( $css, $withslashes ) {
        $pattern = <<<'REGEX'
~ /\* [\s\S]*? (?:\*/|\z) (*SKIP)(*F)
| "(?:[^"\\]++|\\[\s\S])*+(?:"|\z) (*SKIP)(*F)
| '(?:[^'\\]++|\\[\s\S])*+(?:'|\z) (*SKIP)(*F)
| (?<![\w-]) (url\(\s*(["']?)) ([^"'\s()]+) (\2\s*\)) ~ix
REGEX;
        $updated = preg_replace_callback(
            $pattern,
            function ( $parts ) use ( $withslashes ) {
                return $parts[1] . $this->rewrite_value( $parts[3], $withslashes ) . $parts[4];
            },
            $css
        );
        return is_string( $updated ) ? $updated : $css;
    }

    /**
     * Rewrite supported media fields in blocks, builder settings and CSS.
     *
     * @param string $content Post content, a media URL or structured data.
     * @param bool   $withslashes Whether source URLs use slash escaping.
     * @return string
     */
    public function rewrite_advanced( $content, $withslashes ) {
        if ( '' === $this->base_url ) {
            return $content;
        }
        if ( preg_match( '/^\s*[\[{]/', $content ) && is_array( json_decode( $content, true ) ) ) {
            return $this->rewrite_json( $content, $withslashes );
        }
        if ( false === strpos( $content, '<' ) ) {
            if ( preg_match( '/^\s*(?:url\(|[-\w]+\s*:)/i', $content ) && false !== stripos( $content, 'url(' ) ) {
                return $this->rewrite_css( $content, $withslashes );
            }
            return $this->rewrite_value( $content, $withslashes );
        }
        $tags = new \WP_HTML_Tag_Processor( $this->rewrite_html( $content, true, $withslashes ) );
        while ( $tags->next_tag() ) {
            $attributes   = $tags->get_attribute_names_with_prefix( 'data-' ) ?? array();
            $attributes[] = 'style';
            if ( 'VIDEO' === $tags->get_tag() ) {
                $attributes[] = 'poster';
            }
            foreach ( $attributes as $name ) {
                $value = $tags->get_attribute( $name );
                if ( ! is_string( $value ) ) {
                    continue;
                }
                if ( 'style' === $name ) {
                    $updated = $this->rewrite_css( $value, $withslashes );
                } elseif ( 'poster' === $name || self::is_media_field( substr( $name, 5 ) ) || ( in_array( $name, array( 'data-src', 'data-url' ), true ) && in_array( $tags->get_tag(), array( 'IMG', 'SOURCE', 'VIDEO' ), true ) ) ) {
                    $updated = $this->rewrite_value( $value, $withslashes );
                    if ( preg_match( '/^data-(?:bg|background)(?:[-_]?image)?$/i', $name ) && false !== stripos( $value, 'url(' ) ) {
                        $updated = $this->rewrite_css( $value, $withslashes );
                    } elseif ( preg_match( '/^\s*[\[{]/', $value ) ) {
                        $updated = $this->rewrite_json( $value, $withslashes, true );
                    }
                } elseif ( in_array( $name, array( 'data-settings', 'data-options', 'data-config', 'data-attributes' ), true ) ) {
                    $updated = $this->rewrite_json( $value, $withslashes );
                } else {
                    continue;
                }
                if ( $updated !== $value ) {
                    $tags->set_attribute( $name, $updated );
                }
            }
        }

        // Keep block delimiters, other comments and surrounding prose byte-for-byte.
        $content = $tags->get_updated_html();
        $tokens  = wp_html_split( $content );
        if ( ! is_array( $tokens ) ) {
            return $content;
        }
        $in_style = false;
        foreach ( $tokens as $index => $token ) {
            if ( 0 === $index % 2 ) {
                if ( $in_style ) {
                    $tokens[ $index ] = $this->rewrite_css( $token, $withslashes );
                }
            } elseif ( preg_match( '~\A(<!--\s+wp:([\w/-]+)\s+)(\{.*\})(\s*/?-->)\z~is', $token, $block ) ) {
                $media_block      = in_array( $block[2], array( 'image', 'cover', 'gallery', 'media-text', 'video', 'audio', 'file' ), true );
                $tokens[ $index ] = $block[1] . $this->rewrite_json( $block[3], $withslashes, $media_block ) . $block[4];
            } elseif ( preg_match( '#^<(/?)style(?:\s|>)#i', $token, $style ) ) {
                $in_style = '' === $style[1];
            }
        }
        return implode( '', $tokens );
    }
}
