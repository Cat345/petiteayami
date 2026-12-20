<?php


namespace FilterEverything\Filter;

if ( ! defined('ABSPATH') ) {
    exit;
}

class PermalinksTab extends BaseSettings
{
    use SeoTabTrait;
    private $em;

    private $fs;

    protected $page     = 'wpc-filter-admin-permalinks';

    protected $group    = 'wpc_seo_settings_permalinks';

    public $optionName  = 'wpc_filter_permalinks';

    /** @var bool true while syncWithFilters() writes the option, so the form validation stays out */
    private static $syncing = false;

    public function init()
    {
        add_action( 'admin_init', array( $this, 'initSettings') );
        add_filter( 'wpc_pre_save_filter', array( $this, 'maybeAddGlobalPrefix' ) );
        add_filter( 'wpc_after_get_filter', array( $this, 'prependGlobalPrefix' ) );

        add_action( 'after_delete_post', array( $this, 'maybeRemoveGlobalPrefix' ), 10, 2 );

        add_filter( 'pre_update_option', [$this, 'preUpdatePermalinks'], 10, 3 );

        $this->em = Container::instance()->getEntityManager();
        $this->fs = Container::instance()->getFilterService();

    }

    public function initSettings()
    {
        $saved_options = get_option( $this->optionName );
        $flat_entities = $this->em->getFlatEntities();

        register_setting( $this->group, $this->optionName );

        $settings = array(
            'wpc_slugs'      => array(
                'label'  => esc_html__( 'Global URL Var Names', 'filter-everything' ),
            )
        );

        if ( defined('FLRT_FILTERS_PRO') ) {
            $settings = array(
                'wpc_slugs'      => array(
                    'label'  => esc_html__( 'Global filter prefixes and order', 'filter-everything' ),
                )
            );
        }

        if ( ! $saved_options ) {

            add_action('wpc_after_sections_settings_fields_wpc_slugs', array( $this, 'noFiltersMessage' ) );

        } else {
            /**
             * @bug When you draggin field its size is changing.
             */

            // Move post Meta Num values into end of the array
            $sorted_saved_options = $this->movePostMetaNumInTheEnd( $saved_options );

            foreach( $sorted_saved_options as $entity => $slug ) {

                $entity_name = $this->fs->getEntityCanonicalName( $entity );

                $classes = array( 'regular-text' );

                if( defined('FLRT_FILTERS_PRO')  ){
                    $classes[] = 'pro-version';
                }else{
                    $classes[] = 'free-version';
                }

                if ( ! in_array( $entity_name, [ 'post_meta_num', 'tax_numeric', 'post_date', 'post_meta_date' ] ) ) {
                    $classes[] = 'wpc-sortable-row';
                }

                $class = implode( ' ', $classes );

                if( isset( $flat_entities[ $entity_name ] ) ) {

                    $translatable_title = defined('FLRT_FILTERS_PRO') ? sprintf( esc_html__( '%s prefix', 'filter-everything' ), $flat_entities[ $entity_name ] ) : sprintf( '%s', $flat_entities[ $entity_name ] );

                    $settings['wpc_slugs']['fields'][$entity] = array(
                        'type' => 'text',
                        'title' => $translatable_title,
                        'class' => $class,
                        'sortable' => true
                    );
                }
            }
        }
        if (!empty($settings)){
            $first_key = array_key_first($settings);
            $settings = $this->addSectionSettingsWrapper($settings, true);
            add_action('wpc_after_seo_setting_section_title_' . $first_key, array( $this, 'explanationMessage' ));
        }

        $this->registerSettings( $settings, $this->page, $this->optionName );
    }

    public function movePostMetaNumInTheEnd( $saved_options )
    {
        $num_saved_options   = [];
        $other_saved_options = [];

        foreach( $saved_options as $entity => $slug ) {
            if ( ( mb_strpos( $entity, 'post_meta_num' ) !== false ) || ( mb_strpos( $entity, 'tax_numeric' ) !== false ) || ( mb_strpos( $entity, 'post_date' ) !== false ) || ( mb_strpos( $entity, 'post_meta_date' ) !== false ) ) {
                $num_saved_options[ $entity ]   = $slug;
            } else {
                $other_saved_options[ $entity ] = $slug;
            }
        }

        return array_merge( $other_saved_options, $num_saved_options );
    }

    private function updatePostsPrefixes( $prefixChangeFrom, $prefixChangeTo, $entityKey = '' )
    {
        $result = true;

        if( ! $prefixChangeFrom || ! $prefixChangeTo ){
            return false;
        }

        if( $prefixChangeFrom === $prefixChangeTo ){
            return false;
        }

        $args = array(
            'name'           => $prefixChangeFrom,
            'post_type'      => FLRT_FILTERS_POST_TYPE,
            'fields'         => 'ids',
            'posts_per_page' => -1
        );

        $filterPosts = new \WP_Query( $args );
        $postsToChange =  $filterPosts->get_posts();

        if( ! empty( $postsToChange ) ){
            foreach ( $postsToChange as $postId ){
                // Only the filters of the entity whose prefix changed: another entity may
                // share the old prefix by mistake, and its filters must not follow along.
                if ( $entityKey !== '' ) {
                    $content = flrt_safe_unserialize( get_post_field( 'post_content', $postId ) );
                    if ( ! is_array( $content ) || empty( $content['entity'] )
                        || $this->fs->getEntityKey( $content['entity'], isset( $content['e_name'] ) ? $content['e_name'] : '' ) !== $entityKey ) {
                        continue;
                    }
                }

                $toSave = array(
                    'ID' => $postId,
                    'post_name' => $prefixChangeTo
                );

                $toSave = wp_slash( $toSave );

                if( ! wp_update_post( $toSave ) && $result ){
                    $result = false;
                }
            }
        }

        return $result;
    }

    /**
     * Entity key of a filter as the Filter Set form posts it or as it is stored: a taxonomy
     * comes as «taxonomy_pa_size», and a stray e_name posted with it must not end up in the
     * key (that produced keys like «taxonomy_pa_x#attribute_…» that matched nothing).
     *
     * @param array $filter
     * @return string e.g. taxonomy#pa_size, post_meta#_price
     */
    public static function entityKeyOfFilter( $filter )
    {
        $entity = isset( $filter['entity'] ) ? (string) $filter['entity'] : '';
        $e_name = isset( $filter['e_name'] ) ? (string) $filter['e_name'] : '';

        // Full taxonomy name from the form: the taxonomy is in the name, e_name is not used
        if ( strpos( $entity, 'taxonomy_' ) === 0 ) {
            return 'taxonomy#' . substr( $entity, strlen( 'taxonomy_' ) );
        }

        return Container::instance()->getFilterService()->getEntityKey( $entity, $e_name );
    }

    /**
     * Entity keys used by filters that still exist: the filter and its Filter Set are not
     * in the trash, and the Filter Set has not been deleted. Filters left behind by a deleted
     * Filter Set (orphans) do not count.
     *
     * @return array entity key => [ 'prefix' => post_name of its first filter, 'ids' => filter IDs ]
     */
    public static function liveFilterEntities()
    {
        global $wpdb;

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT f.ID, f.post_name, f.post_content
               FROM {$wpdb->posts} f
              INNER JOIN {$wpdb->posts} s ON s.ID = f.post_parent AND s.post_type = %s AND s.post_status NOT IN ( 'trash', 'auto-draft' )
              WHERE f.post_type = %s AND f.post_status NOT IN ( 'trash', 'auto-draft' )
              ORDER BY f.ID",
            FLRT_FILTERS_SET_POST_TYPE,
            FLRT_FILTERS_POST_TYPE
        ) );

        $fs       = Container::instance()->getFilterService();
        $entities = [];

        foreach ( (array) $rows as $row ) {
            $content = flrt_safe_unserialize( $row->post_content );
            if ( ! is_array( $content ) || empty( $content['entity'] ) ) {
                continue;
            }
            $entityKey = $fs->getEntityKey( $content['entity'], isset( $content['e_name'] ) ? $content['e_name'] : '' );
            if ( ! isset( $entities[ $entityKey ] ) ) {
                $entities[ $entityKey ] = [ 'prefix' => $row->post_name, 'ids' => [] ];
            }
            $entities[ $entityKey ]['ids'][] = (int) $row->ID;
        }

        return $entities;
    }

    /**
     * Brings the URL prefixes (option wpc_filter_permalinks, 'entity#e_name' => prefix) in line
     * with the filters that exist. Prefixes of entities no filter uses any more are removed, and
     * an entity a filter uses but the list lacks gets that filter's prefix unless another entity
     * already has it. Prefixes that stay are never changed, so URLs and SEO Rules keep working.
     *
     * Runs after a Filter Set is saved, trashed, restored or deleted (also by WP-Cron) and after
     * an import, which used to leave prefixes of deleted filters behind for good.
     *
     * @return array the prefixes after the sync
     */
    public static function syncWithFilters()
    {
        $optionName = 'wpc_filter_permalinks';
        $prefixes   = get_option( $optionName, [] );
        $prefixes   = is_array( $prefixes ) ? $prefixes : [];
        $entities   = self::liveFilterEntities();

        $synced = array_intersect_key( $prefixes, $entities );

        foreach ( $entities as $entityKey => $entity ) {
            if ( ! isset( $synced[ $entityKey ] ) && $entity['prefix'] !== '' && ! in_array( $entity['prefix'], $synced, true ) ) {
                $synced[ $entityKey ] = $entity['prefix'];
            }
        }

        if ( $synced !== $prefixes ) {
            self::$syncing = true;
            update_option( $optionName, $synced );
            self::$syncing = false;
        }

        return $synced;
    }

    public function preUpdatePermalinks( $prefixesList, $option, $oldPrefixesList )
    {
        if( $option === $this->optionName && ! self::$syncing ){
            if( is_array( $prefixesList ) && ! empty( $prefixesList ) ){
                $validator = new Validator();
                $sanitizedPrefixesList = [];

                foreach( $prefixesList as $entityKey => $prefix ){
                    $prefix = preg_replace( '/[^a-z0-9\-\_]+/', '', mb_strtolower($prefix) );
                    $prefix = trim($prefix, '-');

                    // Ensure, that prefix contains at least one alphabetic character
                    // Also this prevents from empty prefix
                    if( ! $validator->validateAlphabCharsExists( $prefix ) ){
                        add_settings_error( 'general', 'settings_updated', esc_html__( 'The Prefix must contain at least one alphabetical character.', 'filter-everything' ), 'error' );
                        return $oldPrefixesList;
                    }

                    $sanitizedPrefixesList[ $entityKey ] = $prefix;
                }

                foreach( $sanitizedPrefixesList as $entityKey => $prefix ){
                    // Check hyphens problem when cat and cat-x exists
                    if( ! $validator->validatePrefixHyphens( $prefix, $sanitizedPrefixesList ) ){
                        add_settings_error( 'general', 'settings_updated', esc_html__( 'Prefix part before the "-" character can not be equal to another existing prefix.', 'filter-everything' ), 'error' );
                        return $oldPrefixesList;
                    }

                    if( flrt_get_term_by_slug( $prefix ) ){
                        add_settings_error( 'general', 'settings_updated', sprintf( esc_html__( 'Prefix «%s» is not allowed because such a term already exists. Please, use another prefix.', 'filter-everything' ), $prefix ), 'error' );
                        return $oldPrefixesList;
                    }
                }

                if( ! $validator->validateDuplicates( $sanitizedPrefixesList ) ){
                    $duplicates = array_keys( array_filter( array_count_values( $sanitizedPrefixesList ), function ( $count ) { return $count > 1; } ) );
                    add_settings_error( 'general', 'settings_updated', esc_html__( 'Duplicate prefixes. Prefixes should be unique.', 'filter-everything' ) . ' «' . esc_html( implode( '», «', $duplicates ) ) . '»', 'error' );
                    return $oldPrefixesList;
                }

                if( ! is_array( $oldPrefixesList ) ){
                    return $sanitizedPrefixesList;
                }

                // Update all filters with new prefix
                $prefixesChanged = array_diff( $sanitizedPrefixesList, $oldPrefixesList );

                foreach( $prefixesChanged as $entityKey => $prefix ){
                    if( isset( $oldPrefixesList[$entityKey] ) ){
                        $prefixChangeFrom = $oldPrefixesList[$entityKey];
                        $prefixChangeTo   = $sanitizedPrefixesList[$entityKey];
                        $this->updatePostsPrefixes( $prefixChangeFrom, $prefixChangeTo, $entityKey );
                        $this->updatePostsSeoRulesPrefixes( $oldPrefixesList[$entityKey], $prefixChangeTo, $entityKey);
                    }
                }

                return $sanitizedPrefixesList;
            }
        }

        return $prefixesList;
    }

    /**
     * @param string $slugChangeFrom
     * @param string $slugChangeTo
     * @param string $entityKey
     */
    private function updatePostsSeoRulesPrefixes( $slugChangeFrom, $slugChangeTo, $entityKey)
    {
        $result = true;

        if( ! $slugChangeFrom || ! $slugChangeTo ){
            return false;
        }

        if( $slugChangeFrom === $slugChangeTo ){
            return false;
        }

        if(empty($entityKey)){
            return false;
        }


        if (strpos($entityKey, '#') === false) {
            return false;
        }

        $entity = explode('#', $entityKey)[1];

        if(empty($entity)){
            return false;
        }

        if ( ! defined('FLRT_SEO_RULES_POST_TYPE') ) {
            return false;
        }

        $args = array(
            'post_type'      => FLRT_SEO_RULES_POST_TYPE,
            'posts_per_page' => -1,
            'post_status' => array('any')
        );

        $filterPosts = new \WP_Query( $args );
        $postsToChange =  $filterPosts->get_posts();


        if( ! empty( $postsToChange ) ){
            foreach ( $postsToChange as $post){
                $post->post_excerpt = flrt_safe_unserialize($post->post_excerpt);
                if (is_array($post->post_excerpt) && isset($post->post_excerpt[$entity])) {
                    if (mb_strpos($post->post_title, $slugChangeFrom) !== false) {
                        $slugChangeFrom = preg_quote($slugChangeFrom, '/');
                        $new_post_title = preg_replace("#$slugChangeFrom#u", $slugChangeTo, $post->post_title);
                        if ($new_post_title !== $post->post_title) {
                            $toSave = array(
                                'ID' => $post->ID,
                                'post_title' => $new_post_title
                            );

                            $toSave = wp_slash( $toSave );

                            if( ! wp_update_post( $toSave ) && $result ){
                                $result = false;
                            }
                        }
                    }
                }
            }
        }

        return $result;
    }

    // Add previously configured prefix to filter fields before show them
    public function prependGlobalPrefix( $filter )
    {
        $savedPrefixes = get_option( $this->optionName, [] );
        $entityKey     = self::entityKeyOfFilter( $filter );

        if( isset( $savedPrefixes[$entityKey] ) && $savedPrefixes[ $entityKey ] ){
            $filter['slug'] = $savedPrefixes[$entityKey];
        }

        return $filter;
    }

    public function maybeRemoveGlobalPrefix( $postId, $post )
    {
        if( $post->post_type !== FLRT_FILTERS_POST_TYPE ){
            return $postId;
        }
        $thePrefix = $post->post_name;

        $args = array(
            'post_type'         => FLRT_FILTERS_POST_TYPE,
            'posts_per_page'    => 1,
            'post_name__in'     => array( $thePrefix )
        );

        $exists = get_posts( $args );

        if( empty( $exists ) ){
            $savedPrefixes = get_option( $this->optionName, [] );

            foreach ( $savedPrefixes as $entityName => $prefix ){
                if( $thePrefix === $prefix ){
                    unset( $savedPrefixes[$entityName] );
                }
            }

            $this->updatePrefixes( $savedPrefixes );
        }

        return $postId;
    }

    public function maybeAddGlobalPrefix( $filter )
    {
        // Non-path segments we can store in separate settings
        // We need these slugs to have collection of them
        // But these entities shouldn't be available to change segments order.

        $savedPrefixes = get_option( $this->optionName, [] );
        $entityKey     = self::entityKeyOfFilter( $filter );

        // First Global prefix;
        if ( ! $savedPrefixes || empty( $savedPrefixes ) ) {
            $savedPrefixes = [];
            $savedPrefixes[ $entityKey ] = $filter['slug'];
            $this->updatePrefixes( $savedPrefixes );
            return $filter;
        }

        if( isset( $savedPrefixes[ $entityKey ] ) && $savedPrefixes[ $entityKey ] ){
            // Force entity prefix to global before saving it.
            $filter['slug'] = $savedPrefixes[ $entityKey ];
        }else{
            $savedPrefixes[ $entityKey ] = $filter['slug'];
            $this->updatePrefixes( $savedPrefixes );
        }

        return $filter;
    }

    private function updatePrefixes( $prefixes )
    {
        /**
         * @feature Prefix may be deleted if form has old prefixes list and submitted.
         */
        return update_option( $this->optionName, $prefixes );
    }

    public function explanationMessage( $page )
    {
        if( $page === $this->page){
            if( defined('FLRT_FILTERS_PRO') ){
                echo '<p>'.wp_kses( __( 'Edit, drag filter prefixes, and arrange them in the order you need.<br />This order determines the order of the filters in the URL.', 'filter-everything' ), array( 'br' => array() ) ).'</p>'."\r\n";
            }else{
                echo '<p>'.esc_html__( 'Edit var names.', 'filter-everything' ).'</p>'."\r\n";
            }
        }
    }

    function noFiltersMessage($page){
        if( $page === $this->page ){
            echo wp_kses(
                sprintf( __('No filters have been created on this site yet. <a href="%s" target="_blank">Create your first one!</a>', 'filter-everything'), admin_url('post-new.php?post_type=' . FLRT_FILTERS_SET_POST_TYPE) ),
                array( 'a' => array('href' => true, 'target' => true) )
            );
        }
    }

    public function getLabel()
    {
        return  esc_html__('SEO', 'filter-everything');
    }

    public function sectionName()
    {
        return defined('FLRT_FILTERS_PRO') ? esc_html__('URL Prefixes', 'filter-everything') : esc_html__('URL Var Names', 'filter-everything');
    }

    public function getName()
    {
        return 'prefixes';
    }

    public function valid()
    {
        return true;
    }

    public function proSettingsLink(): array
    {
        if( ! defined('FLRT_FILTERS_PRO') ) {
            $links = array(
                array(
                    'link' => flrt_vailable_in_pro_attr_link(),
                    'text' => esc_html__('Indexed Filters', 'filter-everything') . flrt_pro_promo_label()
                ),
                array(
                    'link' => flrt_vailable_in_pro_attr_link(),
                    'text' => esc_html__('Indexing Depth', 'filter-everything') . flrt_pro_promo_label()
                )
            );
            return $links;
        }
        return [];
    }

    public function getFreeLink() : array
    {
        if( ! defined('FLRT_FILTERS_PRO') ) {
            return array(
                'link' => flrt_vailable_in_pro_attr_link(),
                'text' => esc_html__('Import/Export', 'filter-everything') . flrt_pro_promo_label()
            );
        }
        return [];
    }
}