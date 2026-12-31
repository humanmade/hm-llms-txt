/**
 * Adds the "Include in llms.txt" checkbox to the Summary panel of the post editor.
 */
import { CheckboxControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginPostStatusInfo, store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

const META_KEY = '_llms_txt_include';
const SEO_STORE = 'yoast-seo/editor';

/**
 * Renders the checkbox bound to the post's include meta, saved with the post.
 *
 * While the post is set to noindex it cannot be ticked, though a tick can still be
 * removed, and a hint says why it is not listed. The noindex state is read live from
 * the SEO plugin's sidebar, or from the saved post when that is not available.
 *
 * @return {Element} Summary panel row.
 */
function IncludeCheckbox() {
	const { isIncluded, isNoindex } = useSelect( ( select ) => {
		const { getEditedPostAttribute, getCurrentPostAttribute } =
			select( editorStore );
		// '' until the SEO plugin's sidebar has loaded the post, or when it is not active.
		const liveNoindex = select( SEO_STORE )?.getNoIndex?.() ?? '';

		return {
			isIncluded: !! getEditedPostAttribute( 'meta' )?.[ META_KEY ],
			isNoindex:
				liveNoindex === ''
					? !! getCurrentPostAttribute( 'llms_txt_noindex' )
					: liveNoindex === '1',
		};
	}, [] );
	const { editPost } = useDispatch( editorStore );

	return (
		<PluginPostStatusInfo className="llms-txt-include">
			<CheckboxControl
				label={ __( 'Include in llms.txt', 'llms-txt' ) }
				help={
					isNoindex
						? __(
								'Not listed: this post is set to noindex in Yoast SEO.',
								'llms-txt'
							)
						: undefined
				}
				checked={ isIncluded }
				disabled={ isNoindex && ! isIncluded }
				onChange={ ( checked ) =>
					editPost( { meta: { [ META_KEY ]: checked } } )
				}
			/>
		</PluginPostStatusInfo>
	);
}

registerPlugin( 'llms-txt', { render: IncludeCheckbox } );
