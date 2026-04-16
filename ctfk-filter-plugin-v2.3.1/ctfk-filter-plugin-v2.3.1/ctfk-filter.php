<?php
/**
 * Plugin Name: CTFK Filter Bar (Context-Aware)
 * Description: Dynamic WooCommerce product filter bar with fabric, season, theme and price filters.
 *              Now with context-aware filtering—shows only terms available in current result set.
 *              Use shortcode [ctfk_filter_bar].
 * Version:     2.3.1
 * Author:      Utsav Manandhar
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: ctfk-filter
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CTFKF_VERSION', '2.3.1' );
define( 'CTFKF_PATH',    plugin_dir_path( __FILE__ ) );
define( 'CTFKF_URL',     plugin_dir_url( __FILE__ ) );

// ========================================
// ASSET REGISTRATION & ENQUEUEING
// ========================================
add_action( 'wp_enqueue_scripts', 'ctfkf_register_assets' );
function ctfkf_register_assets() {
    // Font Awesome 6.5.0 loaded from cdnjs CDN.
    // SRI integrity is added via the filter below.
    wp_register_style(  'ctfkf-fa',     'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css', array(), '6.5.0' );
    wp_register_style(  'ctfkf-style',  CTFKF_URL . 'assets/css/filter-bar.css', array( 'ctfkf-fa' ), CTFKF_VERSION );
    wp_register_script( 'ctfkf-script', CTFKF_URL . 'assets/js/filter-bar.js',   array(),             CTFKF_VERSION, true );
}

/**
 * Inject SRI integrity and crossorigin attributes on the Font Awesome CDN tag.
 *
 * This prevents a compromised CDN from injecting malicious CSS.
 * The hash below is for Font Awesome 6.5.0 all.min.css from cdnjs.
 * To verify or update the hash visit:
 *   https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css
 * and use the SRI Hash Generator at https://www.srihash.org/
 */
add_filter( 'style_loader_tag', 'ctfkf_fa_add_sri', 10, 2 );
function ctfkf_fa_add_sri( $html, $handle ) {
    if ( 'ctfkf-fa' !== $handle ) {
        return $html;
    }
    // sha512 hash for Font Awesome 6.5.0 all.min.css (cdnjs build).
    // IMPORTANT: verify this matches before deploying to production.
    $integrity = 'sha512-Avb2QUunaEgbv41nPXAXfpPbCHx3zT9Z8m1RU+mMEu5q1+tVMKFAKNr7KSo99+hHPpBTnJT/2eRhslPZwjSGQ==';
    $html = str_replace(
        " rel='stylesheet'",
        " rel='stylesheet' integrity='" . esc_attr( $integrity ) . "' crossorigin='anonymous' referrerpolicy='no-referrer'",
        $html
    );
    return $html;
}

// ========================================
// CONTEXT-AWARE QUERY BUILDERS
// ========================================

/**
 * Detect current query context and return WP_Query args for product matching.
 * Used to determine which products are visible on the current page/archive/shortcode.
 *
 * @param string $exclude_taxonomy Optional. Exclude a specific taxonomy from filtering (for context-aware term generation).
 * @return array WP_Query arguments for the current context
 */
function ctfkf_get_current_query_context( $exclude_taxonomy = '' ) {
    $args = array(
        'post_type'      => 'product',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'tax_query'      => array(),
    );

    // ---- Main Query Context ----
    // If we're on a shop, category, tag, or product archive, use those filters
    if ( is_shop() ) {
        // Shop page – no category filter needed
    } elseif ( is_product_category() ) {
        $cat = get_queried_object();
        if ( $cat ) {
            $args['tax_query'][] = array(
                'taxonomy' => 'product_cat',
                'field'    => 'term_id',
                'terms'    => $cat->term_id,
            );
        }
    } elseif ( is_product_tag() ) {
        $tag = get_queried_object();
        if ( $tag ) {
            $args['tax_query'][] = array(
                'taxonomy' => 'product_tag',
                'field'    => 'term_id',
                'terms'    => $tag->term_id,
            );
        }
    } elseif ( is_product_taxonomy() ) {
        $term = get_queried_object();
        if ( $term ) {
            $args['tax_query'][] = array(
                'taxonomy' => $term->taxonomy,
                'field'    => 'term_id',
                'terms'    => $term->term_id,
            );
        }
    }

    // ---- Apply Active Filter Parameters ----
    // These are the user-selected filters (from GET parameters)
    // CHANGED: Now includes pa_* attribute taxonomies
    $tax_query = isset( $args['tax_query'] ) ? (array) $args['tax_query'] : array();

    foreach ( $_GET as $key => $value ) {
        if ( strpos( $key, 'filter_' ) !== 0 || empty( $value ) ) continue;
        $taxonomy = substr( $key, 7 );
        
        // FIXED: Removed the skipping of pa_* taxonomies - they should be included!
        // This allows WooCommerce attribute filters to work properly
        
        if ( ! taxonomy_exists( $taxonomy ) ) continue;
        
        // CONTEXT-AWARE EXCLUSION: If this taxonomy should be excluded (for building available terms),
        // skip it here to avoid overly restrictive filtering
        if ( $exclude_taxonomy && $taxonomy === $exclude_taxonomy ) {
            continue;
        }

        $slugs    = array_filter( array_map( 'sanitize_title', explode( ',', wp_unslash( $value ) ) ) );
        $operator = ( ! empty( $_GET[ 'query_type_' . $taxonomy ] ) && wp_unslash( $_GET[ 'query_type_' . $taxonomy ] ) === 'and' ) ? 'AND' : 'IN';

        if ( $slugs ) {
            $tax_query[] = array(
                'taxonomy' => $taxonomy,
                'field'    => 'slug',
                'terms'    => $slugs,
                'operator' => $operator,
            );
        }
    }

    // ---- Apply Price Filter ----
    $min_price = isset( $_GET['min_price'] ) ? floatval( $_GET['min_price'] ) : null;
    $max_price = isset( $_GET['max_price'] ) ? floatval( $_GET['max_price'] ) : null;

    if ( $min_price !== null || $max_price !== null ) {
        $meta_query = isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array();
        $meta_query[] = ctfkf_price_clause( $min_price, $max_price );
        $args['meta_query'] = $meta_query;
    }

    // ---- Finalize tax_query ----
    if ( ! empty( $tax_query ) ) {
        if ( count( $tax_query ) > 1 && ! isset( $tax_query['relation'] ) ) {
            $tax_query['relation'] = 'AND';
        }
        $args['tax_query'] = $tax_query;
    }

    return $args;
}

/**
 * Get product IDs for the current query context.
 * These are the products that will be displayed.
 *
 * @param string $exclude_taxonomy Optional. Exclude a specific taxonomy from filtering.
 * @return array Array of product post IDs
 */
function ctfkf_get_current_product_ids( $exclude_taxonomy = '' ) {
    $context_args = ctfkf_get_current_query_context( $exclude_taxonomy );
    $query        = new WP_Query( $context_args );
    return $query->posts;
}

/**
 * Get available terms for a taxonomy based on the current product context.
 * Only returns terms that are actually assigned to products in the current result set.
 *
 * CONTEXT-AWARE: When building available options for one taxonomy, we exclude that
 * taxonomy's own currently selected filter but respect all other active filters.
 *
 * @param string $taxonomy    Taxonomy slug (e.g., 'pa_fabric', 'pa_season', 'product_tag')
 * @param array  $product_ids Optional. If provided, use these product IDs. Otherwise auto-detect from context.
 * @return array Array of WP_Term objects available in the current context
 */
function ctfkf_get_context_aware_terms( $taxonomy, $product_ids = null ) {
    if ( ! taxonomy_exists( $taxonomy ) ) {
        return array();
    }

    // Get product IDs if not provided.
    // CONTEXT-AWARE: When building available options, EXCLUDE this taxonomy's own filter
    // to show all available options, not just the restricted set from already selected values
    if ( null === $product_ids ) {
        $product_ids = ctfkf_get_current_product_ids( $taxonomy );
    }

    // If no products match current context, return empty array
    if ( empty( $product_ids ) ) {
        return array();
    }

    // Query for terms assigned to these products
    $terms = get_terms( array(
        'taxonomy'   => $taxonomy,
        'object_ids' => $product_ids,
        'hide_empty' => false,
    ) );

    return is_wp_error( $terms ) ? array() : $terms;
}

/**
 * Helper: Build a price clause for meta_query
 */
function ctfkf_price_clause( $min, $max ) {
    $c = array( 'key' => '_price', 'type' => 'NUMERIC' );
    if ( $min !== null && $max !== null ) {
        $c['value']   = array( $min, $max );
        $c['compare'] = 'BETWEEN';
    } elseif ( $min !== null ) {
        $c['value']   = $min;
        $c['compare'] = '>=';
    } else {
        $c['value']   = $max;
        $c['compare'] = '<=';
    }
    return $c;
}

/**
 * Helper: Check if a term is currently selected in the filter
 */
function ctfkf_is_term_checked( $taxonomy, $term_slug ) {
    $filter_key = 'filter_' . $taxonomy;
    if ( ! isset( $_GET[ $filter_key ] ) ) {
        return false;
    }
    
    $value = wp_unslash( $_GET[ $filter_key ] );
    $selected = array_filter( array_map( 'sanitize_title', explode( ',', $value ) ) );
    return in_array( $term_slug, $selected, true );
}

/**
 * Helper: Get current min_price from GET
 */
function ctfkf_get_current_min_price() {
    return isset( $_GET['min_price'] ) ? floatval( $_GET['min_price'] ) : '';
}

/**
 * Helper: Get current max_price from GET
 */
function ctfkf_get_current_max_price() {
    return isset( $_GET['max_price'] ) ? floatval( $_GET['max_price'] ) : '';
}

/**
 * Returns the price range options displayed in the filter bar.
 *
 * Labels use the active WooCommerce currency symbol automatically.
 * Ranges are filterable so themes or plugins can replace them entirely:
 *
 *   add_filter( 'ctfkf_price_ranges', function( $ranges ) {
 *       $s = html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
 *       return array(
 *           array( 'label' => __( 'All Prices', 'ctfk-filter' ), 'value' => '' ),
 *           array( 'label' => "Under {$s}50",  'value' => '0-50' ),
 *           array( 'label' => "{$s}50–{$s}150", 'value' => '50-150' ),
 *           array( 'label' => "{$s}150+",        'value' => '150-999999' ),
 *       );
 *   } );
 *
 * Each range must have:
 *   'label' (string) – displayed to the user.
 *   'value' (string) – empty string means "All Prices"; otherwise "min-max" (e.g. '20-50').
 *
 * @return array
 */
function ctfkf_get_price_ranges() {
    // Decode HTML entities so the symbol renders correctly in JS-generated labels.
    $s = function_exists( 'get_woocommerce_currency_symbol' )
        ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' )
        : '$';

    $ranges = array(
        array(
            /* translators: Option meaning no price filter is applied */
            'label' => __( 'All Prices', 'ctfk-filter' ),
            'value' => '',
        ),
        array(
            /* translators: %s = currency symbol (e.g. $, €, £) */
            'label' => sprintf( __( 'Under %s20', 'ctfk-filter' ), $s ),
            'value' => '0-20',
        ),
        array(
            /* translators: %1$s = currency symbol repeated */
            'label' => sprintf( __( '%1$s20 \u2013 %1$s50', 'ctfk-filter' ), $s ),
            'value' => '20-50',
        ),
        array(
            'label' => sprintf( __( '%1$s50 \u2013 %1$s100', 'ctfk-filter' ), $s ),
            'value' => '50-100',
        ),
        array(
            /* translators: %s = currency symbol */
            'label' => sprintf( __( '%s100+', 'ctfk-filter' ), $s ),
            'value' => '100-999999',
        ),
    );

    return apply_filters( 'ctfkf_price_ranges', $ranges );
}

/**
 * Detect if the current page is a WooCommerce Season attribute archive (pa_season).
 *
 * Checks both is_tax( 'pa_season' ) for direct taxonomy archives and the queried
 * object's taxonomy as a fallback, so it works regardless of how the archive is
 * registered or how early this function is called.
 *
 * @return bool True when browsing a pa_season term archive, false everywhere else.
 */
function ctfkf_is_season_page() {
    // Primary: WordPress knows we are on a pa_season taxonomy page
    if ( is_tax( 'pa_season' ) ) {
        return true;
    }

    // Fallback: is_product_taxonomy() is true and the queried term belongs to pa_season
    if ( is_product_taxonomy() ) {
        $term = get_queried_object();
        if ( $term instanceof WP_Term && $term->taxonomy === 'pa_season' ) {
            return true;
        }
    }

    return false;
}

/**
 * Get the top-level product_cat terms (departments) that are present in a given
 * set of products, resolving child categories up to their topmost ancestor.
 *
 * Example: a product in "Women > Dresses > Dresses & tunics" will be counted
 * under the "Women" department, not under the child categories.
 *
 * @param  array $product_ids Array of product post IDs to examine.
 * @return array Array of WP_Term objects for the unique top-level categories found.
 */
function ctfkf_get_department_terms( $product_ids ) {
    if ( empty( $product_ids ) ) {
        return array();
    }

    // Fetch every product_cat term assigned to these products (any depth)
    $all_terms = get_terms( array(
        'taxonomy'   => 'product_cat',
        'object_ids' => $product_ids,
        'hide_empty' => false,
    ) );

    if ( is_wp_error( $all_terms ) || empty( $all_terms ) ) {
        return array();
    }

    // Walk every term up to its root ancestor to find top-level departments
    $top_level_ids = array();
    foreach ( $all_terms as $term ) {
        // get_ancestors() returns IDs from immediate parent to root; root is last
        $ancestors = get_ancestors( $term->term_id, 'product_cat', 'taxonomy' );
        if ( empty( $ancestors ) ) {
            // This term has no parent – it IS a top-level category
            $top_level_ids[ $term->term_id ] = $term->term_id;
        } else {
            // The last element is the topmost ancestor (the department)
            $root_id = end( $ancestors );
            $top_level_ids[ $root_id ] = $root_id;
        }
    }

    if ( empty( $top_level_ids ) ) {
        return array();
    }

    // Return the actual WP_Term objects, sorted by name
    $department_terms = get_terms( array(
        'taxonomy'   => 'product_cat',
        'include'    => array_values( $top_level_ids ),
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ) );

    return is_wp_error( $department_terms ) ? array() : $department_terms;
}

// ========================================
// SHORTCODE: CONTEXT-AWARE FILTER BAR
// ========================================

add_shortcode( 'ctfk_filter_bar', 'ctfkf_shortcode' );
function ctfkf_shortcode( $atts ) {
    if ( ! function_exists( 'WC' ) ) {
        return '<p>' . esc_html__( 'WooCommerce is required for the filter bar component.', 'ctfk-filter' ) . '</p>';
    }

    // Safe enqueueing only when the shortcode is actually used
    wp_enqueue_style(  'ctfkf-style' );
    wp_enqueue_script( 'ctfkf-script' );

    $atts = shortcode_atts( array(
        'action_url'      => '',
        'fabric_taxonomy' => 'pa_fabric',
        'season_taxonomy' => 'pa_season',
        'theme_taxonomy'  => 'product_tag',
        'show_fabric'     => 'yes',
        'show_season'     => 'yes',
        'show_theme'      => 'yes',
        'show_price'      => 'yes',
    ), $atts, 'ctfk_filter_bar' );

    $action_url = esc_url_raw( $atts['action_url'] );

    // ---- Detect whether we are on a Season taxonomy archive ----
    // On season pages the Season filter is replaced by a Department filter.
    $is_season_page = ctfkf_is_season_page();

    // ---- CONTEXT-AWARE: Get product IDs for this context ----
    // This gets ALL matching products (without any filter applied yet)
    $product_ids = ctfkf_get_current_product_ids();

    // ---- Get only available terms in this context ----
    // When building available options for each taxonomy, we exclude that taxonomy's
    // own currently-selected filter so the options don't collapse unhelpfully.
    $fabric_terms = ( $atts['show_fabric'] === 'yes' )
        ? ctfkf_get_context_aware_terms( $atts['fabric_taxonomy'], ctfkf_get_current_product_ids( $atts['fabric_taxonomy'] ) )
        : array();

    // Season page  → show Department filter (top-level product categories).
    // Normal page  → show Season filter as usual.
    $season_terms     = array();
    $department_terms = array();

    if ( $is_season_page ) {
        // Build department list from products in this season, respecting any
        // other active filters (e.g. fabric) but NOT filtering by product_cat
        // itself so all departments that have products remain selectable.
        $department_terms = ctfkf_get_department_terms(
            ctfkf_get_current_product_ids( 'product_cat' )
        );
    } elseif ( $atts['show_season'] === 'yes' ) {
        $season_terms = ctfkf_get_context_aware_terms(
            $atts['season_taxonomy'],
            ctfkf_get_current_product_ids( $atts['season_taxonomy'] )
        );
    }

    $theme_terms = ( $atts['show_theme'] === 'yes' )
        ? ctfkf_get_context_aware_terms( $atts['theme_taxonomy'], ctfkf_get_current_product_ids( $atts['theme_taxonomy'] ) )
        : array();

    $show_price = ( $atts['show_price'] === 'yes' ) && is_user_logged_in();

    // ---- Prepare data for JS enhancements ----
    $filter_data = array(
        'available_terms' => array(
            $atts['fabric_taxonomy'] => wp_list_pluck( $fabric_terms, 'slug' ),
            $atts['season_taxonomy'] => wp_list_pluck( $season_terms, 'slug' ),
            $atts['theme_taxonomy']  => wp_list_pluck( $theme_terms, 'slug' ),
            'product_cat'            => wp_list_pluck( $department_terms, 'slug' ),
        ),
        'product_count'  => count( $product_ids ),
        'is_season_page' => $is_season_page,
        // Price ranges: dynamic values driven by WooCommerce currency + filterable hook
        'price_ranges'   => ctfkf_get_price_ranges(),
        // i18n strings used in JS-generated UI (chip labels, aria attributes)
        'i18n'           => array(
            'chip_fabric'     => __( 'Fabric',      'ctfk-filter' ),
            'chip_season'     => __( 'Season',      'ctfk-filter' ),
            'chip_department' => __( 'Department',  'ctfk-filter' ),
            'chip_theme'      => __( 'Theme',       'ctfk-filter' ),
            'chip_price'      => __( 'Price',       'ctfk-filter' ),
            'remove_filter'   => __( 'Remove filter', 'ctfk-filter' ),
        ),
    );

    ob_start();
    ?>
    <div class="filter-container ctfk-fouc-protect" style="opacity: 0; visibility: hidden; transition: opacity 0.3s ease;" data-filter-config="<?php echo esc_attr( wp_json_encode( $filter_data ) ); ?>">
        <div class="ctf-filter-bar" id="ctfFilterBar">
            <div class="ctf-filter-shell">

                <div class="mobile-filter-navbar" id="mobileFilterNavbar">
                    <div class="mobile-filter-navbar-left">
                        <div class="mobile-filter-navbar-icon"><i class="fa-solid fa-sliders"></i></div>
                        <div class="mobile-filter-navbar-text">
                            <span class="mobile-filter-navbar-label"><?php echo esc_html__( 'Filter Products', 'ctfk-filter' ); ?></span>
                            <div class="mobile-filter-navbar-title-row">
                                <span class="mobile-filter-navbar-title"><?php echo esc_html__( 'Refine Selection', 'ctfk-filter' ); ?></span>
                                <span id="mobileFilterBadge"></span>
                            </div>
                        </div>
                    </div>
                    <div class="mobile-filter-navbar-chevron"><i class="fa-solid fa-chevron-down"></i></div>
                </div>

                <form id="ctfFilterForm" class="ctf-filter-form"
                      data-action-url="<?php echo esc_attr( $action_url ); ?>"
                      action="<?php echo esc_attr( $action_url ); ?>"
                      method="get"
                      data-tax-fabric="<?php echo esc_attr( $atts['fabric_taxonomy'] ); ?>"
                      data-tax-season="<?php echo esc_attr( $atts['season_taxonomy'] ); ?>"
                      data-tax-theme="<?php echo esc_attr( $atts['theme_taxonomy'] ); ?>"
                      data-tax-department="product_cat"
                      data-is-season-page="<?php echo $is_season_page ? '1' : '0'; ?>">

                    <div class="mobile-form-header">
                        <span class="mobile-form-title"><?php echo esc_html__( 'Filter Products', 'ctfk-filter' ); ?></span>
                        <button type="button" class="mobile-form-close" id="mobileFormCloseBtn"><i class="fa-solid fa-xmark"></i></button>
                    </div>

                    <div class="sidebar-body">
                        <div class="filter-groups-row">

                            <?php if ( ! empty( $fabric_terms ) ) : ?>
                            <div class="ctf-filter-group">
                                <button type="button" class="ctf-filter-toggle">
                                    <div class="ctf-toggle-main">
                                        <div class="ctf-toggle-topline"><i class="fa-solid fa-scissors"></i><span><?php echo esc_html__( 'Sort by', 'ctfk-filter' ); ?></span></div>
                                        <div class="ctf-toggle-title-row"><span class="ctf-toggle-title"><?php echo esc_html__( 'Fabric', 'ctfk-filter' ); ?></span></div>
                                    </div>
                                    <span class="toggle-icon"><i class="fa-solid fa-chevron-down"></i></span>
                                </button>
                                <div class="ctf-filter-dropdown">
                                    <?php foreach ( $fabric_terms as $term ) : ?>
                                        <label>
                                            <input type="checkbox" 
                                                   name="fabric" 
                                                   value="<?php echo esc_attr( $term->slug ); ?>" 
                                                   data-term-id="<?php echo esc_attr( $term->term_id ); ?>"
                                                   <?php checked( ctfkf_is_term_checked( $atts['fabric_taxonomy'], $term->slug ) ); ?>>
                                            <?php echo esc_html( $term->name ); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if ( $is_season_page && ! empty( $department_terms ) ) : ?>
                            <!-- DEPARTMENT filter: shown only on Season archive pages -->
                            <div class="ctf-filter-group">
                                <button type="button" class="ctf-filter-toggle">
                                    <div class="ctf-toggle-main">
                                        <div class="ctf-toggle-topline"><i class="fa-solid fa-store"></i><span><?php echo esc_html__( 'Sort by', 'ctfk-filter' ); ?></span></div>
                                        <div class="ctf-toggle-title-row"><span class="ctf-toggle-title"><?php echo esc_html__( 'Category', 'ctfk-filter' ); ?></span></div>
                                    </div>
                                    <span class="toggle-icon"><i class="fa-solid fa-chevron-down"></i></span>
                                </button>
                                <div class="ctf-filter-dropdown">
                                    <?php foreach ( $department_terms as $term ) : ?>
                                        <label>
                                            <input type="checkbox"
                                                   name="department"
                                                   value="<?php echo esc_attr( $term->slug ); ?>"
                                                   data-term-id="<?php echo esc_attr( $term->term_id ); ?>"
                                                   <?php checked( ctfkf_is_term_checked( 'product_cat', $term->slug ) ); ?>>
                                            <?php echo esc_html( $term->name ); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php elseif ( ! $is_season_page && ! empty( $season_terms ) ) : ?>
                            <!-- SEASON filter: shown on normal pages -->
                            <div class="ctf-filter-group">
                                <button type="button" class="ctf-filter-toggle">
                                    <div class="ctf-toggle-main">
                                        <div class="ctf-toggle-topline"><i class="fa-solid fa-sun"></i><span><?php echo esc_html__( 'Sort by', 'ctfk-filter' ); ?></span></div>
                                        <div class="ctf-toggle-title-row"><span class="ctf-toggle-title"><?php echo esc_html__( 'Season', 'ctfk-filter' ); ?></span></div>
                                    </div>
                                    <span class="toggle-icon"><i class="fa-solid fa-chevron-down"></i></span>
                                </button>
                                <div class="ctf-filter-dropdown">
                                    <?php foreach ( $season_terms as $term ) : ?>
                                        <label>
                                            <input type="checkbox" 
                                                   name="season" 
                                                   value="<?php echo esc_attr( $term->slug ); ?>" 
                                                   data-term-id="<?php echo esc_attr( $term->term_id ); ?>"
                                                   <?php checked( ctfkf_is_term_checked( $atts['season_taxonomy'], $term->slug ) ); ?>>
                                            <?php echo esc_html( $term->name ); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if ( ! empty( $theme_terms ) ) : ?>
                            <div class="ctf-filter-group">
                                <button type="button" class="ctf-filter-toggle">
                                    <div class="ctf-toggle-main">
                                        <div class="ctf-toggle-topline"><i class="fa-solid fa-palette"></i><span><?php echo esc_html__( 'Sort by', 'ctfk-filter' ); ?></span></div>
                                        <div class="ctf-toggle-title-row"><span class="ctf-toggle-title"><?php echo esc_html__( 'Style / Theme', 'ctfk-filter' ); ?></span></div>
                                    </div>
                                    <span class="toggle-icon"><i class="fa-solid fa-chevron-down"></i></span>
                                </button>
                                <div class="ctf-filter-dropdown">
                                    <?php foreach ( $theme_terms as $term ) : ?>
                                        <label>
                                            <input type="checkbox" 
                                                   name="theme" 
                                                   value="<?php echo esc_attr( $term->slug ); ?>" 
                                                   data-term-id="<?php echo esc_attr( $term->term_id ); ?>"
                                                   <?php checked( ctfkf_is_term_checked( $atts['theme_taxonomy'], $term->slug ) ); ?>>
                                            <?php echo esc_html( $term->name ); ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if ( $show_price ) : ?>
                            <div class="ctf-filter-group">
                                <button type="button" class="ctf-filter-toggle">
                                    <div class="ctf-toggle-main">
                                        <div class="ctf-toggle-topline"><i class="fa-solid fa-tag"></i><span><?php echo esc_html__( 'Sort by', 'ctfk-filter' ); ?></span></div>
                                        <div class="ctf-toggle-title-row"><span class="ctf-toggle-title"><?php echo esc_html__( 'Price Range', 'ctfk-filter' ); ?></span></div>
                                    </div>
                                    <span class="toggle-icon"><i class="fa-solid fa-chevron-down"></i></span>
                                </button>
                                <div class="ctf-filter-dropdown">
                                    <div id="ctfPriceOptions" class="price-range-group"></div>
                                </div>
                            </div>
                            <?php endif; ?>

                        </div>
                    </div>

                    <div class="ctf-filter-actions">
                        <button type="submit" class="ctf-apply-btn"><i class="fa-solid fa-check"></i><span><?php echo esc_html__( 'Apply', 'ctfk-filter' ); ?></span></button>
                        <button type="button" class="ctf-clear-btn" id="ctfClearFilters"><i class="fa-solid fa-rotate-left"></i><span><?php echo esc_html__( 'Clear', 'ctfk-filter' ); ?></span></button>
                    </div>

                </form>
            </div>
        </div>

        <div class="ctf-active-filters-wrap" id="ctfActiveFiltersWrap" style="display:none;">
            <div class="ctf-active-filters" id="ctfActiveFilters"></div>
            <button type="button" class="ctf-remove-all" id="ctfRemoveAllFilters"><?php echo esc_html__( 'Clear All', 'ctfk-filter' ); ?></button>
        </div>
    </div>

    <script>
        window.addEventListener('load', function() {
            var foucElements = document.querySelectorAll('.ctfk-fouc-protect');
            foucElements.forEach(function(el) {
                el.style.visibility = 'visible';
                el.style.opacity = '1';
            });
        });
    </script>
    <?php

    return ob_get_clean();
}

// ========================================
// MAIN QUERY HOOK (for traditional shop/category pages)
// ========================================

add_action( 'pre_get_posts', 'ctfkf_apply_to_main_query', 20 );
function ctfkf_apply_to_main_query( $query ) {
    if ( is_admin() || ! $query->is_main_query() ) {
        return;
    }

    if ( ! ( is_shop() || is_product_taxonomy() || is_product_category() || is_product_tag() || is_post_type_archive( 'product' ) ) ) {
        return;
    }

    // Use is_array() guards: casting an unset WP_Query property with (array)''
    // produces array('') which corrupts tax/meta queries when written back.
    $raw_tax    = $query->get( 'tax_query' );
    $tax_query  = is_array( $raw_tax ) ? $raw_tax : array();
    $raw_meta   = $query->get( 'meta_query' );
    $meta_query = is_array( $raw_meta ) ? $raw_meta : array();
    $added = false;

    // ---- FIXED: Apply taxonomy filters including pa_* attribute taxonomies ----
    // Previously this was skipping pa_* taxonomies, which broke attribute filtering.
    // Now all taxonomies are properly handled.
    foreach ( $_GET as $key => $value ) {
        if ( strpos( $key, 'filter_' ) !== 0 || empty( $value ) ) {
            continue;
        }

        $taxonomy = substr( $key, 7 );

        // REMOVED: The old code that was skipping pa_* taxonomies
        // if ( strpos( $taxonomy, 'pa_' ) === 0 ) { continue; }
        // This was the root cause of Issue #1

        if ( ! taxonomy_exists( $taxonomy ) ) {
            continue;
        }

        $slugs    = array_filter( array_map( 'sanitize_title', explode( ',', wp_unslash( $value ) ) ) );
        $operator = ( ! empty( $_GET[ 'query_type_' . $taxonomy ] ) && wp_unslash( $_GET[ 'query_type_' . $taxonomy ] ) === 'and' ) ? 'AND' : 'IN';

        if ( $slugs ) {
            $tax_query[] = array(
                'taxonomy' => $taxonomy,
                'field'    => 'slug',
                'terms'    => $slugs,
                'operator' => $operator,
            );
            $added = true;
        }
    }

    // ---- FIXED: Apply price filter to main query ----
    // Previously price filtering was only in the shortcode hook, not in pre_get_posts.
    // Now it's properly applied to main archive pages too.
    $min_price = isset( $_GET['min_price'] ) ? floatval( $_GET['min_price'] ) : null;
    $max_price = isset( $_GET['max_price'] ) ? floatval( $_GET['max_price'] ) : null;

    if ( $min_price !== null || $max_price !== null ) {
        $meta_query[] = ctfkf_price_clause( $min_price, $max_price );
        $added = true;
    }

    if ( ! empty( $meta_query ) && ! $added ) {
        // No filters active and meta_query hasn't changed — leave it alone.
        // (Previously this wrote meta_query back unconditionally, which could
        //  interfere with WooCommerce's own visibility meta query.)
    }

    if ( $added ) {
        if ( ! empty( $meta_query ) ) {
            $query->set( 'meta_query', $meta_query );
        }
        if ( count( $tax_query ) > 1 && ! isset( $tax_query['relation'] ) ) {
            $tax_query['relation'] = 'AND';
        }
        $query->set( 'tax_query', $tax_query );
    }
}

// ========================================
// SHORTCODE QUERY HOOK (for Elementor & other shortcodes)
// ========================================

add_filter( 'woocommerce_shortcode_products_query', 'ctfkf_apply_to_shortcode', 20 );
function ctfkf_apply_to_shortcode( $args ) {
    $tax_query = isset( $args['tax_query'] ) ? (array) $args['tax_query'] : array();

    foreach ( $_GET as $key => $value ) {
        if ( strpos( $key, 'filter_' ) !== 0 || empty( $value ) ) {
            continue;
        }

        $taxonomy = substr( $key, 7 );

        if ( ! taxonomy_exists( $taxonomy ) ) {
            continue;
        }

        $slugs    = array_filter( array_map( 'sanitize_title', explode( ',', wp_unslash( $value ) ) ) );
        $operator = ( ! empty( $_GET[ 'query_type_' . $taxonomy ] ) && wp_unslash( $_GET[ 'query_type_' . $taxonomy ] ) === 'and' ) ? 'AND' : 'IN';

        if ( $slugs ) {
            $tax_query[] = array(
                'taxonomy' => $taxonomy,
                'field'    => 'slug',
                'terms'    => $slugs,
                'operator' => $operator,
            );
        }
    }

    if ( count( $tax_query ) > 1 && ! isset( $tax_query['relation'] ) ) {
        $tax_query['relation'] = 'AND';
    }

    if ( ! empty( $tax_query ) ) {
        $args['tax_query'] = $tax_query;
    }

    // ---- Apply price filter ----
    $min = isset( $_GET['min_price'] ) ? floatval( $_GET['min_price'] ) : null;
    $max = isset( $_GET['max_price'] ) ? floatval( $_GET['max_price'] ) : null;

    if ( $min !== null || $max !== null ) {
        $meta = isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array();
        $meta[] = ctfkf_price_clause( $min, $max );
        $args['meta_query'] = $meta;
    }

    return $args;
}

// ========================================
// CANONICAL REDIRECT FILTERS
// ========================================

add_filter( 'woocommerce_redirect_single_search_result', '__return_false' );
add_filter( 'redirect_canonical', 'ctfkf_disable_canonical_on_filter', 10, 2 );
function ctfkf_disable_canonical_on_filter( $redirect_url, $requested_url ) {
    if ( is_admin() ) {
        return $redirect_url;
    }

    foreach ( $_GET as $key => $value ) {
        if ( strpos( $key, 'filter_' ) === 0 || in_array( $key, array( 'min_price', 'max_price', 'product_tag', 'query_type_pa_fabric', 'query_type_pa_season' ), true ) ) {
            return false;
        }
    }

    return $redirect_url;
}