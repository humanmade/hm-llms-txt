<?php
/**
 * Adds Settings → llms.txt on each site.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Settings_Page;

use LlmsTxt;
use LlmsTxt\Builder;
use LlmsTxt\Collector;
use LlmsTxt\Settings;
use LlmsTxt\Template;
use LlmsTxt\Yoast;
use WP_Post_Type;

defined( 'ABSPATH' ) || exit;

const SLUG     = 'llms-txt';
const DOCS_URL = 'https://llmstxt.org/';

/**
 * Hides a post type's limit while the type is unticked, and shows the notice that matches the two serve switches as they change, so the page needs no script.
 */
const STYLES = '.llms-txt-type-limit { margin: 4px 0 12px 24px; }
.llms-txt-type:not(:has(input[type="checkbox"]:checked)) .llms-txt-type-limit { display: none; }
.llms-txt-categories { max-height: 16em; overflow-y: auto; }
form:has(#llms-txt-enabled option[value="1"]:checked) .llms-txt-notice-off,
form:has(#llms-txt-enabled option[value="0"]:checked) .llms-txt-notice-private,
form:has(#llms-txt-serve-when-private option[value="1"]:checked) .llms-txt-notice-private { display: none; }';

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'admin_menu', __NAMESPACE__ . '\\add_page' );
	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_styles' );
}

/**
 * Adds Settings → llms.txt.
 *
 * @return void
 */
function add_page(): void {
	add_options_page( 'llms.txt', 'llms.txt', 'manage_options', SLUG, __NAMESPACE__ . '\\render_page' );
}

/**
 * Adds the page's styles on Settings → llms.txt only.
 *
 * @param string $hook_suffix Admin page hook suffix.
 * @return void
 */
function enqueue_styles( string $hook_suffix ): void {
	if ( $hook_suffix !== 'settings_page_' . SLUG ) {
		return;
	}

	wp_register_style( 'llms-txt-settings', false, [], LlmsTxt\VERSION );
	wp_enqueue_style( 'llms-txt-settings' );
	wp_add_inline_style( 'llms-txt-settings', STYLES );
}

/**
 * Renders the settings page, saved through options.php.
 *
 * @return void
 */
function render_page(): void {
	$values = get_option( Settings\OPTION, [] );
	?>
	<div class="wrap">
		<h1>llms.txt</h1>
		<p>
			<?php
			printf(
				/* translators: %s: link to the llms.txt documentation. */
				esc_html__( 'llms.txt is a Markdown file that points AI tools to the most useful pages on this site. %s', 'llms-txt' ),
				'<a href="' . esc_url( DOCS_URL ) . '">' . esc_html__( 'Read the llms.txt documentation', 'llms-txt' ) . '</a>'
			);
			?>
		</p>
		<?php // novalidate: a browser refuses to submit an invalid limit it has hidden, with no message. sanitize() caps the limits. ?>
		<form method="post" action="options.php" novalidate>
			<?php settings_fields( Settings\GROUP ); ?>
			<?php render_fields( is_array( $values ) ? $values : [] ); ?>
			<?php // Last, so its absence tells sanitize() that PHP's input limit cut the post short. ?>
			<input type="hidden" name="<?php echo esc_attr( Settings\OPTION . '[complete]' ); ?>" value="1">
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/**
 * Renders the settings fields, showing the plugin's default for any setting not saved.
 *
 * @param array $saved Saved values.
 * @return void
 */
function render_fields( array $saved ): void {
	$values   = $saved + Settings\DEFAULTS;
	$template = Builder\template( Template\entries( Collector\post_types(), Collector\taxonomies() ) );
	?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="llms-txt-enabled"><?php esc_html_e( 'Enable llms.txt', 'llms-txt' ); ?></label></th>
			<td><?php render_switch( 'enabled', $values ); ?></td>
		</tr>
		<tr>
			<th scope="row"><label for="llms-txt-serve-when-private"><?php esc_html_e( 'Enable while search engines are discouraged', 'llms-txt' ); ?></label></th>
			<td>
				<?php // Greyed out on a public site, where it changes nothing. ?>
				<?php render_switch( 'serve_when_private', $values, true, (int) get_option( 'blog_public' ) >= 1 ); ?>
				<p class="description" id="llms-txt-serve-when-private-description"><?php esc_html_e( 'Enable when the discourage search engines setting is on.', 'llms-txt' ); ?></p>
			</td>
		</tr>
	</table>
	<?php render_notices(); ?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="llms-txt-template"><?php esc_html_e( 'Template', 'llms-txt' ); ?></label></th>
			<td>
				<textarea id="llms-txt-template" class="large-text code" rows="16" maxlength="<?php echo esc_attr( (string) Settings\MAX_TEMPLATE_LENGTH ); ?>" name="<?php echo esc_attr( Settings\OPTION . '[template]' ); ?>" aria-describedby="llms-txt-template-description"><?php echo esc_textarea( $template ); ?></textarea>
				<p class="description" id="llms-txt-template-description">
					<?php esc_html_e( 'Do not remove anything with {{}}.', 'llms-txt' ); ?>
					<?php esc_html_e( 'llms.txt is written from this Markdown. Each {{}} line is replaced by the links of a post type or taxonomy, and the ## heading above it names that section. Ticking a post type adds its section.', 'llms-txt' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Post types with the checkbox', 'llms-txt' ); ?></th>
			<td>
				<fieldset aria-describedby="llms-txt-post-types-description">
					<legend class="screen-reader-text"><?php esc_html_e( 'Post types with the checkbox', 'llms-txt' ); ?></legend>
					<?php // Browsers send nothing for unticked boxes; this empty entry makes "none ticked" a saved choice. ?>
					<input type="hidden" name="<?php echo esc_attr( Settings\OPTION . '[post_types][]' ); ?>" value="">
					<?php
					$chosen = Settings\chosen_post_types();

					foreach ( Settings\eligible_post_types() as $type ) {
						render_post_type( $type, in_array( $type->name, $chosen, true ) );
					}
					?>
					<p class="description" id="llms-txt-post-types-description">
						<?php
						echo esc_html( sprintf(
							/* translators: 1: default number of posts listed per type, 2: minimum, 3: maximum. */
							__( 'Default is %1$d, Minimum is %2$d, Maximum is %3$d.', 'llms-txt' ),
							Settings\DEFAULT_POSTS_PER_TYPE,
							Settings\MIN_POSTS_PER_TYPE,
							Settings\MAX_POSTS_PER_TYPE
						) );
						?>
					</p>
				</fieldset>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Categories', 'llms-txt' ); ?></th>
			<td>
				<fieldset aria-describedby="llms-txt-categories-description">
					<legend class="screen-reader-text"><?php esc_html_e( 'Categories', 'llms-txt' ); ?></legend>
					<div class="llms-txt-categories">
						<?php
						$excluded = array_flip( $values['excluded_categories'] );

						foreach ( category_labels() as $term_id => $label ) :
							// The tick comes before "shown", so a post cut off between them keeps the category's stored state.
							?>
							<label><input type="checkbox" name="<?php echo esc_attr( Settings\OPTION . '[listed_categories][]' ); ?>" value="<?php echo esc_attr( (string) $term_id ); ?>" <?php checked( ! isset( $excluded[ $term_id ] ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
							<input type="hidden" name="<?php echo esc_attr( Settings\OPTION . '[shown_categories][]' ); ?>" value="<?php echo esc_attr( (string) $term_id ); ?>">
						<?php endforeach; ?>
					</div>
					<p class="description" id="llms-txt-categories-description">
						<?php
						$number = Collector\terms_per_taxonomy( 'category' );
						echo esc_html( sprintf(
							/* translators: %d: how many categories the Categories section lists. */
							_n( 'Ticked categories can appear in the Categories section, which lists the %d category with the most posts. New categories are ticked.', 'Ticked categories can appear in the Categories section, which lists the %d with the most posts. New categories are ticked.', $number, 'llms-txt' ),
							$number
						) );
						?>
					</p>
				</fieldset>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="llms-txt-use-cornerstone"><?php esc_html_e( 'Cornerstone content', 'llms-txt' ); ?></label></th>
			<td>
				<?php
				$cornerstone_available = Yoast\is_active() && Yoast\cornerstone_feature_on();
				render_switch( 'use_cornerstone', $values, true, ! $cornerstone_available );
				?>
				<p class="description" id="llms-txt-use-cornerstone-description">
					<?php
					if ( $cornerstone_available ) {
						esc_html_e( 'Shows Cornerstone content selected from Yoast', 'llms-txt' );
					} else {
						esc_html_e( 'Requires Cornerstone content to be turned on in Yoast SEO.', 'llms-txt' );
					}
					?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="llms-txt-show-sitemap"><?php esc_html_e( 'Optional section', 'llms-txt' ); ?></label></th>
			<td>
				<?php render_switch( 'show_sitemap', $values, true ); ?>
				<p class="description" id="llms-txt-show-sitemap-description"><?php esc_html_e( "Adds an Optional section linking the site's sitemap, where LLMs can find pages the file does not list. Off leaves the section out.", 'llms-txt' ); ?></p>
			</td>
		</tr>
	</table>
	<?php
}

/**
 * Renders the reasons the site may serve no llms.txt, below the two switches that decide it.
 *
 * The stylesheet shows the one that matches the switches. A filter's answer does not follow
 * them: it is asked what it does to a site that is on, and to one that is off.
 *
 * @return void
 */
function render_notices(): void {
	$blog_id = get_current_blog_id();

	if ( ! apply_filters( 'llms_txt_enabled', true, $blog_id ) ) {
		?>
		<div class="notice notice-warning inline">
			<p><?php esc_html_e( 'The llms_txt_enabled filter turns llms.txt off for this site. The settings below are saved but have no effect.', 'llms-txt' ); ?></p>
		</div>
		<?php
		return;
	}

	if ( apply_filters( 'llms_txt_enabled', false, $blog_id ) ) {
		return;
	}
	?>
	<div class="notice notice-warning inline llms-txt-notice-off">
		<p><?php esc_html_e( 'llms.txt is off for this site. The settings below are saved but have no effect until Enable llms.txt is on.', 'llms-txt' ); ?></p>
	</div>
	<?php if ( (int) get_option( 'blog_public' ) < 1 ) : ?>
		<div class="notice notice-warning inline llms-txt-notice-private">
			<p>
				<?php
				printf(
					/* translators: %s: link to the search engine visibility setting. */
					esc_html__( 'llms.txt is off because this site is not public. The settings below are saved but have no effect until you change the site\'s %s.', 'llms-txt' ),
					'<a href="' . esc_url( admin_url( 'options-reading.php' ) ) . '">' . esc_html__( 'search engine visibility', 'llms-txt' ) . '</a>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>
	<?php
}

/**
 * Renders a post type's checkbox, with its limit indented below it.
 *
 * @param WP_Post_Type $type   Post type.
 * @param bool         $chosen Whether it is ticked.
 * @return void
 */
function render_post_type( WP_Post_Type $type, bool $chosen ): void {
	$limit_id = 'llms-txt-limit-' . $type->name;
	?>
	<div class="llms-txt-type">
		<label><input type="checkbox" name="<?php echo esc_attr( Settings\OPTION . '[post_types][]' ); ?>" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( $chosen ); ?>> <?php echo esc_html( $type->label ); ?></label>
		<p class="llms-txt-type-limit">
			<label for="<?php echo esc_attr( $limit_id ); ?>"><?php esc_html_e( 'Most listed', 'llms-txt' ); ?><span class="screen-reader-text"> <?php echo esc_html( $type->label ); ?></span></label>
			<input type="number" id="<?php echo esc_attr( $limit_id ); ?>" class="small-text" min="<?php echo esc_attr( (string) Settings\MIN_POSTS_PER_TYPE ); ?>" max="<?php echo esc_attr( (string) Settings\MAX_POSTS_PER_TYPE ); ?>"
				name="<?php echo esc_attr( Settings\OPTION . '[posts_per_type][' . $type->name . ']' ); ?>" value="<?php echo esc_attr( (string) Settings\posts_per_type( $type->name ) ); ?>">
		</p>
	</div>
	<?php
}

/**
 * Returns every category's label, empty categories included, keyed by term ID and sorted by label.
 *
 * A child's label names its parents, such as "Region › News", so two with the same name can be told apart.
 *
 * @return array<int, string>
 */
function category_labels(): array {
	$categories = get_terms( [
		'taxonomy'               => 'category',
		'hide_empty'             => false,
		'update_term_meta_cache' => false,
	] );
	$by_id      = is_array( $categories ) ? array_column( $categories, null, 'term_id' ) : [];
	$labels     = [];

	foreach ( $by_id as $term_id => $category ) {
		$names = [ $category->name ];
		$seen  = [ $term_id => true ];

		// A hierarchy edited in the database can loop; never visit a category twice.
		for ( $parent = $category->parent; isset( $by_id[ $parent ] ) && ! isset( $seen[ $parent ] ); $parent = $by_id[ $parent ]->parent ) {
			array_unshift( $names, $by_id[ $parent ]->name );
			$seen[ $parent ] = true;
		}

		$labels[ $term_id ] = implode( ' › ', $names );
	}

	natcasesort( $labels );

	return $labels;
}

/**
 * Renders an on/off select.
 *
 * @param string $key       Setting key.
 * @param array  $values    Values to show.
 * @param bool   $described Whether a description with the ID `llms-txt-{key}-description` follows it.
 * @param bool   $disabled  Whether it is greyed out. A hidden field sends the stored value instead, because a disabled field is not submitted and the save would drop it.
 * @return void
 */
function render_switch( string $key, array $values, bool $described = false, bool $disabled = false ): void {
	$choices = [
		'1' => __( 'On', 'llms-txt' ),
		'0' => __( 'Off', 'llms-txt' ),
	];
	$current = $values[ $key ] ? '1' : '0';
	$id      = 'llms-txt-' . str_replace( '_', '-', $key );
	$name    = Settings\OPTION . "[{$key}]";
	?>
	<?php if ( $disabled ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $current ); ?>">
	<?php endif; ?>
	<select id="<?php echo esc_attr( $id ); ?>"<?php echo $disabled ? ' disabled' : ' name="' . esc_attr( $name ) . '"'; ?><?php echo $described ? ' aria-describedby="' . esc_attr( $id . '-description' ) . '"' : ''; ?>>
		<?php foreach ( $choices as $value => $label ) : ?>
			<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $current, (string) $value ); ?>><?php echo esc_html( $label ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
}
