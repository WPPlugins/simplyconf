<?php

if ( ! defined('ABSPATH')) {
	exit;
}

/**
 * Shared helper utilities for SimplyConf routes.
 */
class SimplyConf_Helpers {

	/**
	 * Fetch and decode custom-field values for a given entity.
	 *
	 * Retrieves all custom-field values for $entity_id / $entity_type from the
	 * custom_values table and JSON-decodes any array values (e.g. checkbox groups).
	 *
	 * @param int    $entity_id   The entity's primary key (abstract_id, user_id, etc.)
	 * @param string $entity_type One of 'abstract', 'user', 'author', 'review'
	 * @return array Array of ['field_id' => int, 'value' => mixed] rows.
	 */
	public static function get_entity_custom_fields( $entity_id, $entity_type ) {
		global $wpdb;
		$custom_values_tbl = SimplyConf_DB::get_table('custom_values');

		$fields = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT field_id, value FROM {$custom_values_tbl} WHERE entity_id = %d AND entity_type = %s",
				$entity_id,
				$entity_type
			),
			ARRAY_A
		);

		foreach ($fields as &$field) {
			$field['value'] = self::decode_custom_field_value($field['value']);
		}

		return $fields;
	}

	/**
	 * Normalize a custom-field value for storage.
	 *
	 * Checkbox groups arrive as arrays. sanitize_text_field() returns '' for an
	 * array (see _sanitize_text_fields() in core), so calling it directly on one
	 * silently destroys the value — which is what happened to every checkbox
	 * selected during registration. Sanitize each element instead, then
	 * JSON-encode so decode_custom_field_value() can restore the array.
	 *
	 * Every writer must go through this: the encode side and the decode side
	 * only agree because they are defined next to each other.
	 *
	 * @param mixed $value Raw value from the request.
	 * @return string Value ready for the custom_values.value column.
	 */
	public static function prepare_custom_field_value( $value ) {
		if ( ! is_array($value) ) {
			// textarea is a supported field type, and sanitize_text_field()
			// collapses newlines — which would quietly flatten every multi-line
			// answer. The textarea variant strips the same markup but keeps them.
			return sanitize_textarea_field($value);
		}

		$clean = array();
		foreach ($value as $item) {
			// No current field type produces nested values, and
			// sanitize_text_field() would blank them anyway — dropping them beats
			// storing a silent empty string among real selections.
			if ( is_array($item) || is_object($item) ) {
				continue;
			}
			// Array elements are checkbox/multi-select option labels, which are
			// single-line by construction.
			$clean[] = sanitize_text_field($item);
		}

		return wp_json_encode(array_values($clean));
	}

	/**
	 * Sanitize an abstract's rich-text body.
	 *
	 * The abstract description is a genuine WYSIWYG field, and AbstractView
	 * renders it through dangerouslySetInnerHTML — so it is meant to contain
	 * HTML and must not be flattened with sanitize_text_field(), which would
	 * destroy every author's formatting.
	 *
	 * wp_kses_post() keeps the formatting tags an author legitimately uses
	 * while removing <script>, <iframe> and every on* handler. That matters
	 * because POST /abstracts only requires is_user_logged_in(): on a
	 * conference with open registration, anyone who signs up could otherwise
	 * store markup that executes in the browser of the admins, track chairs
	 * and reviewers who open their submission.
	 *
	 * @param string $html Raw description from the request.
	 * @return string Safe HTML.
	 */
	public static function sanitize_rich_text( $html ) {
		if ( ! is_string($html) ) {
			return '';
		}

		return wp_kses_post($html);
	}

	/**
	 * Restore a stored custom-field value.
	 *
	 * @param string $value Raw column value.
	 * @return mixed Array for JSON-encoded values, otherwise the value unchanged.
	 */
	public static function decode_custom_field_value( $value ) {
		$decoded = json_decode($value, true);

		if ( JSON_ERROR_NONE === json_last_error() && is_array($decoded) ) {
			return $decoded;
		}

		return $value;
	}
}
