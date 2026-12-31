<?php
/**
 * Adds the llms.txt choice to Bulk Edit on the post list, and saves it.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Bulk_Edit;

use LlmsTxt;
use LlmsTxt\Admin_List;
use LlmsTxt\Yoast;

defined( 'ABSPATH' ) || exit;

const FIELD = 'llms_txt_include';

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'bulk_edit_custom_box', __NAMESPACE__ . '\\render' );
	add_action( 'bulk_edit_posts', __NAMESPACE__ . '\\save', 10, 2 );
}

/**
 * Renders the llms.txt choice in the Bulk Edit panel.
 *
 * Only in the slot of the llms.txt column, which `Admin_List` adds only to post types with the checkbox.
 *
 * @param string $column Column the panel is rendering a field for.
 * @return void
 */
function render( string $column ): void {
	if ( $column !== Admin_List\COLUMN ) {
		return;
	}
	?>
	<fieldset class="inline-edit-col-right">
		<div class="inline-edit-col">
			<label class="inline-edit-group">
				<span class="title">llms.txt</span>
				<select name="<?php echo esc_attr( FIELD ); ?>">
					<option value=""><?php esc_html_e( '— No Change —', 'llms-txt' ); ?></option>
					<option value="1"><?php esc_html_e( 'Include', 'llms-txt' ); ?></option>
					<option value="0"><?php esc_html_e( 'Exclude', 'llms-txt' ); ?></option>
				</select>
			</label>
		</div>
	</fieldset>
	<?php
}

/**
 * Ticks or unticks the bulk-edited posts.
 *
 * Core passes only the posts the user could edit, after checking the bulk-edit nonce.
 * A noindex post is not ticked, as in the editor.
 *
 * @param int[] $updated          IDs of the posts core updated.
 * @param array $shared_post_data Submitted Bulk Edit values.
 * @return void
 */
function save( array $updated, array $shared_post_data ): void {
	$choice = $shared_post_data[ FIELD ] ?? '';

	if ( $choice !== '1' && $choice !== '0' ) {
		return;
	}

	$use_yoast = Yoast\is_active();

	foreach ( $updated as $post_id ) {
		if ( $choice === '0' ) {
			delete_post_meta( $post_id, LlmsTxt\META_INCLUDE );
		} elseif ( ! $use_yoast || ! Yoast\is_noindex( $post_id ) ) {
			update_post_meta( $post_id, LlmsTxt\META_INCLUDE, '1' );
		}
	}
}
