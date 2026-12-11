<?php
/**
 * Generic fallback guidance for rules without full docs (translatable).
 *
 * @package GracefulAC
 */

namespace GracefulAC\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Category-level "how to fix" text and issue owner explanations.
 */
final class FallbackDocs {

	/**
	 * Generic "how to fix" paragraph for an axe category tag.
	 *
	 * @param string $category axe category tag, for example 'cat.forms'.
	 * @return string
	 */
	public static function for_category( string $category ): string {
		switch ( $category ) {
			case 'cat.keyboard':
				return __( 'Make sure people can reach and use this part of the page with only a keyboard. Press the Tab key to move through the page and check that every link, button and form field can be reached, shows where you are, and works with Enter or Space. If the problem is in your theme, a plugin or a builder widget, update it and report the issue to its developer.', 'graceful-accessibility-checker' );

			case 'cat.text-alternatives':
				return __( 'Add a short text description to this image, icon or media item so people who cannot see it get the same information. Describe what it shows or what it does. If it is only decoration, mark it as decorative so screen readers skip it. Check the alt text or label settings of the block, widget or plugin that shows it.', 'graceful-accessibility-checker' );

			case 'cat.aria':
				return __( 'This element uses ARIA code, which gives screen readers extra information, but the code is not set up correctly. It usually comes from a theme, plugin or builder rather than your writing. Update the part that creates it to the latest version, and report the issue to its developer if it continues. If you added the code yourself, check it or remove it.', 'graceful-accessibility-checker' );

			case 'cat.name-role-value':
				return __( 'Screen readers cannot tell what this control is or what it is called. Give every link, button and control clear text or a label that says what it does. If it comes from your theme, a plugin or a builder widget, look for a label setting, or ask its developer to fix it.', 'graceful-accessibility-checker' );

			case 'cat.time-and-media':
				return __( 'Check that videos and audio have captions or a transcript, and that nothing moves, blinks or plays sound on its own without a way to pause or stop it. Look in the settings of the block, widget or plugin that shows the media.', 'graceful-accessibility-checker' );

			case 'cat.forms':
				return __( 'Make sure every form field has a clear, visible label that says what to enter, and that instructions and error messages are easy to find. Most form plugins have a Label setting for each field. Make sure it is filled in and not hidden.', 'graceful-accessibility-checker' );

			case 'cat.structure':
				return __( 'This part of the page is not built in a way that screen readers understand, for example a list or a table that is coded incorrectly. Recreate it with the proper block or tool, such as the List or Table block, instead of pasted or custom code.', 'graceful-accessibility-checker' );

			case 'cat.color':
				return __( 'Make sure text stands out clearly from its background and that information is not shown by color alone. Choose darker text or a lighter background, and add underlines, icons or words where color is used to show meaning. If the colors come from your theme, change them in the theme settings.', 'graceful-accessibility-checker' );

			case 'cat.parsing':
				return __( 'The code for this part of the page has a mistake, such as an ID used more than once. It usually comes from a theme, plugin, builder or pasted code. Update the part that creates it, check any custom HTML you added, and report the issue to the developer if it continues.', 'graceful-accessibility-checker' );

			case 'cat.semantics':
				return __( 'This part of the page does not use the right building blocks, such as headings, lists or page areas, to show how the content is organized. Use real headings in order, real lists for lists, and make sure the theme marks the header, main content and footer areas.', 'graceful-accessibility-checker' );

			case 'cat.language':
				return __( 'Make sure the page language is set correctly, so screen readers use the right pronunciation. Set your site language in Settings, General, Site Language. If the issue remains, it comes from your theme templates or a language plugin.', 'graceful-accessibility-checker' );

			case 'cat.sensory-and-visual-cues':
				return __( 'Make sure the page works for people who zoom in, use a small screen, or cannot rely on shape, size or position alone. Do not block zooming, keep buttons and links large enough to tap, and give instructions in words, not only by where something is or how it looks.', 'graceful-accessibility-checker' );

			case 'cat.tables':
				return __( 'Make sure data tables have header cells, so screen readers can tell people which row and column each value belongs to. In the Table block, turn on the Header section in the Block settings sidebar. Do not use tables only to lay out the page.', 'graceful-accessibility-checker' );

			default:
				return __( 'Read the description of this issue and check the part of the page it points to. If it is in your content, edit that block or widget. If it comes from your theme, a plugin or a builder, update it and contact its developer with the details shown here.', 'graceful-accessibility-checker' );
		}
	}

	/**
	 * Plain-language explanation of where an issue comes from.
	 *
	 * @param string $owner Owner key: content, builder, theme, plugin or unknown.
	 * @return string
	 */
	public static function owner_explanation( string $owner ): string {
		switch ( $owner ) {
			case 'content':
				return __( 'Comes from the content of this post or page. You can usually fix it right here in the editor.', 'graceful-accessibility-checker' );

			case 'builder':
				return __( 'Comes from a page builder layout, such as a widget, module or element. Change it in the page builder for this page.', 'graceful-accessibility-checker' );

			case 'theme':
				return __( 'Comes from your theme\'s templates, such as the header or footer. Changes are needed in the theme or its settings.', 'graceful-accessibility-checker' );

			case 'plugin':
				return __( 'Comes from a plugin\'s output, such as a widget, form or shortcode. Check that plugin\'s settings or ask its developer.', 'graceful-accessibility-checker' );

			default:
				return __( 'We could not tell where this comes from. Check whether it appears on other pages too. If it does, it is probably part of your theme or a plugin.', 'graceful-accessibility-checker' );
		}
	}

	/**
	 * Short translatable label for an owner key.
	 *
	 * @param string $owner Owner key: content, builder, theme, plugin or unknown.
	 * @return string
	 */
	public static function owner_label( string $owner ): string {
		switch ( $owner ) {
			case 'content':
				return __( 'Content', 'graceful-accessibility-checker' );

			case 'builder':
				return __( 'Builder', 'graceful-accessibility-checker' );

			case 'theme':
				return __( 'Theme', 'graceful-accessibility-checker' );

			case 'plugin':
				return __( 'Plugin', 'graceful-accessibility-checker' );

			default:
				return __( 'Unknown', 'graceful-accessibility-checker' );
		}
	}
}
