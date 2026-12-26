<?php
/**
 * Advanced Custom Fields (ACF): the fields of a post that WPWriter may read or change.
 *
 * WPWriter has no access to any field until a site administrator allows it, field by field, under
 * WPWriter > Custom fields. Values are read and saved with ACF's own functions, and only for fields that ACF
 * shows on that very post. The fields do not have to be visible in the REST API ("Show in REST API" can stay off).
 *
 * @package YLabs_AI_Site_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Which fields are allowed: array( post type => array( field key => 'read' or 'write' ) ).
const WPM_CONNECTOR_OPTION_ACF = 'wpm_connector_acf_fields';
const WPM_CONNECTOR_ACF_SLUG   = 'wpm-connector-acf';

/**
 * True when ACF (or its fork Secure Custom Fields) is active.
 *
 * @return bool
 */
function wpm_connector_acf_active() {
	foreach ( array( 'acf_get_field_groups', 'acf_get_fields', 'acf_validate_value', 'get_field', 'update_field' ) as $function ) {
		if ( ! function_exists( $function ) ) {
			return false;
		}
	}
	return true;
}

/**
 * The field types WPWriter can read and change.
 *
 * @return string[]
 */
function wpm_connector_acf_types() {
	return array( 'text', 'textarea', 'number', 'true_false', 'checkbox', 'select', 'radio', 'date_picker' );
}

/**
 * The stored list of allowed fields.
 *
 * @return array<string,array<string,string>>
 */
function wpm_connector_acf_allowed() {
	$allowed = get_option( WPM_CONNECTOR_OPTION_ACF, array() );
	return is_array( $allowed ) ? $allowed : array();
}

/**
 * True for a field of a supported type that stands on its own (not a copy made by a clone field).
 *
 * @param array $field ACF field.
 * @return bool
 */
function wpm_connector_acf_supported( $field ) {
	return is_array( $field ) && ! empty( $field['key'] ) && ! empty( $field['name'] ) && empty( $field['_clone'] )
		&& in_array( $field['type'], wpm_connector_acf_types(), true );
}

/**
 * True when the value stored under the name of this field was saved by another field that still exists.
 *
 * @param array $field   ACF field.
 * @param int   $post_id Post ID.
 * @return bool
 */
function wpm_connector_acf_belongs_to_other( $field, $post_id ) {
	$owner = get_post_meta( $post_id, '_' . $field['name'], true );
	return is_string( $owner ) && 0 === strpos( $owner, 'field_' ) && $owner !== $field['key'] && (bool) acf_get_field( $owner );
}

/**
 * The allowed fields that ACF shows on this post now, by field key. Checked again on every request.
 *
 * @param WP_Post $post The post.
 * @return array<string,array> Field key => the ACF field, with 'wpm_access' and 'wpm_group' added.
 */
function wpm_connector_acf_fields_of_post( $post ) {
	$allowed = wpm_connector_acf_allowed();
	$allowed = isset( $allowed[ $post->post_type ] ) && is_array( $allowed[ $post->post_type ] ) ? $allowed[ $post->post_type ] : array();
	$fields  = array();
	if ( empty( $allowed ) ) {
		return $fields;
	}
	$groups = acf_get_field_groups( array( 'post_id' => $post->ID ) );
	$names  = array();
	foreach ( $groups as $group ) {
		$names = array_merge( $names, wp_list_pluck( (array) acf_get_fields( $group ), 'name' ) );
	}
	$names = array_count_values( array_filter( $names, 'is_string' ) );
	foreach ( $groups as $group ) {
		foreach ( (array) acf_get_fields( $group ) as $field ) {
			if ( ! wpm_connector_acf_supported( $field ) || ! isset( $allowed[ $field['key'] ] ) ) {
				continue;
			}
			// ACF stores values by name. Two fields with one name share one value, and one of them may not be allowed.
			if ( 1 !== $names[ $field['name'] ] || wpm_connector_acf_belongs_to_other( $field, $post->ID ) ) {
				continue;
			}
			$field['wpm_access']     = 'write' === $allowed[ $field['key'] ] && empty( $field['readonly'] ) && empty( $field['disabled'] ) ? 'write' : 'read';
			$field['wpm_group']      = $group['title'];
			$fields[ $field['key'] ] = $field;
		}
	}
	return $fields;
}

/**
 * The value of a field in the form WPWriter uses: true/false, a number, YYYY-MM-DD, a list of choices, or text.
 * Null means empty. A field that was never saved gives ACF's default value.
 *
 * @param array $field   ACF field.
 * @param int   $post_id Post ID.
 * @return mixed
 */
function wpm_connector_acf_read( $field, $post_id ) {
	$value = get_field( $field['key'], $post_id, false );
	if ( 'true_false' === $field['type'] ) {
		return (bool) $value;
	}
	if ( wpm_connector_acf_is_list( $field ) ) {
		$picked = array();
		foreach ( (array) $value as $one ) {
			if ( is_scalar( $one ) && '' !== (string) $one ) {
				$picked[] = (string) $one;
			}
		}
		return $picked;
	}
	if ( is_array( $value ) ) {
		$value = reset( $value );
	}
	if ( null === $value || false === $value || '' === $value || ! is_scalar( $value ) ) {
		return null;
	}
	if ( 'number' === $field['type'] && is_numeric( $value ) ) {
		return $value + 0;
	}
	if ( 'date_picker' === $field['type'] && preg_match( '/^(\d{4})(\d{2})(\d{2})$/', (string) $value, $date ) ) {
		return $date[1] . '-' . $date[2] . '-' . $date[3];
	}
	return (string) $value;
}

/**
 * True when the field holds several choices.
 *
 * @param array $field ACF field.
 * @return bool
 */
function wpm_connector_acf_is_list( $field ) {
	return 'checkbox' === $field['type'] || ( 'select' === $field['type'] && ! empty( $field['multiple'] ) );
}

/**
 * Check a new value and give the form ACF stores.
 *
 * @param array $field ACF field.
 * @param mixed $value The value WPWriter sent.
 * @return mixed|WP_Error
 */
function wpm_connector_acf_prepare( $field, $value ) {
	if ( null === $value || '' === $value || array() === $value ) {
		return new WP_Error( 'wpm_acf_empty', 'got no value; to empty a field, name it in "clear"' );
	}
	switch ( $field['type'] ) {
		case 'true_false':
			if ( in_array( $value, array( true, 1, '1', 'true' ), true ) ) {
				return 1;
			}
			if ( in_array( $value, array( false, 0, '0', 'false' ), true ) ) {
				return 0;
			}
			return new WP_Error( 'wpm_acf_value', 'takes only true or false' );

		case 'number':
			$text = is_int( $value ) || is_float( $value ) ? wp_json_encode( $value ) : ( is_string( $value ) ? trim( $value ) : '' );
			if ( ! preg_match( '/^-?\d+(\.\d+)?$/', $text ) ) {
				return new WP_Error( 'wpm_acf_value', 'takes only a number' );
			}
			$number = (float) $text;
			if ( is_numeric( $field['min'] ) && $number < (float) $field['min'] ) {
				return new WP_Error( 'wpm_acf_value', 'must be ' . $field['min'] . ' or more' );
			}
			if ( is_numeric( $field['max'] ) && $number > (float) $field['max'] ) {
				return new WP_Error( 'wpm_acf_value', 'must be ' . $field['max'] . ' or less' );
			}
			if ( is_numeric( $field['step'] ) && (float) $field['step'] > 0 ) {
				$steps = ( $number - ( is_numeric( $field['min'] ) ? (float) $field['min'] : 0 ) ) / (float) $field['step'];
				if ( abs( $steps - round( $steps ) ) > 0.000001 ) {
					return new WP_Error( 'wpm_acf_value', 'goes in steps of ' . $field['step'] );
				}
			}
			return $text;

		case 'date_picker':
			if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-?(\d{2})-?(\d{2})$/', trim( $value ), $date )
				|| ! checkdate( (int) $date[2], (int) $date[3], (int) $date[1] ) ) {
				return new WP_Error( 'wpm_acf_value', 'takes only a real date, written as YYYY-MM-DD' );
			}
			return $date[1] . $date[2] . $date[3];

		case 'checkbox':
		case 'select':
		case 'radio':
			$list    = wpm_connector_acf_is_list( $field );
			$choices = array_map( 'strval', array_keys( (array) $field['choices'] ) );
			if ( ! $list && is_array( $value ) ) {
				return new WP_Error( 'wpm_acf_value', 'takes only one choice' );
			}
			$picked = array();
			foreach ( (array) $value as $one ) {
				if ( ! ( is_string( $one ) || is_int( $one ) || is_float( $one ) ) || ! in_array( (string) $one, $choices, true ) ) {
					return new WP_Error( 'wpm_acf_value', 'takes only these choices: ' . implode( ', ', array_slice( $choices, 0, 50 ) ) );
				}
				$picked[] = (string) $one;
			}
			return $list ? array_values( array_unique( $picked ) ) : $picked[0];

		default:
			if ( ! ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) ) {
				return new WP_Error( 'wpm_acf_value', 'takes only text' );
			}
			$text = (string) $value;
			if ( 'text' === $field['type'] && preg_match( '/[\r\n]/', $text ) ) {
				return new WP_Error( 'wpm_acf_value', 'takes only one line of text' );
			}
			// The same rule as WordPress itself: only users who may save any HTML can save any HTML.
			$clean = false !== strpos( $text, '<' ) && ! current_user_can( 'unfiltered_html' ) ? wp_kses_post( $text ) : $text;
			if ( '' === trim( $clean ) ) {
				return new WP_Error( 'wpm_acf_value', 'has no text that the connected WordPress user may save' );
			}
			return $clean;
	}
}

/**
 * Ask ACF, and any rule the site itself added, whether this value is valid (required, maximum length and so on).
 *
 * @param array $field ACF field.
 * @param mixed $value The value as ACF stores it.
 * @return true|WP_Error
 */
function wpm_connector_acf_validate( $field, $value ) {
	acf_reset_validation_errors();
	$valid  = acf_validate_value( $value, $field, 'acf[' . $field['key'] . ']' );
	$errors = acf_get_validation_errors();
	acf_reset_validation_errors();
	if ( $valid && empty( $errors ) ) {
		return true;
	}
	$message = ! empty( $errors[0]['message'] ) ? wp_strip_all_tags( $errors[0]['message'] ) : 'is not valid';
	return new WP_Error( 'wpm_acf_value', 'was refused by the site: ' . $message );
}

/**
 * One field as WPWriter sees it.
 *
 * @param array $field   ACF field.
 * @param int   $post_id Post ID.
 * @return array
 */
function wpm_connector_acf_describe( $field, $post_id ) {
	$result = array(
		'key'      => $field['key'],
		'name'     => $field['name'],
		'label'    => wp_strip_all_tags( $field['label'] ),
		'group'    => wp_strip_all_tags( $field['wpm_group'] ),
		'type'     => $field['type'],
		'value'    => wpm_connector_acf_read( $field, $post_id ),
		'saved'    => metadata_exists( 'post', $post_id, $field['name'] ),
		'editable' => 'write' === $field['wpm_access'],
		'required' => ! empty( $field['required'] ),
		// ACF shows this field in the editor only under a condition. That is no permission: the administrator allowed it.
		'conditional' => ! empty( $field['conditional_logic'] ),
	);
	foreach ( array( 'min', 'max', 'step', 'maxlength' ) as $rule ) {
		if ( isset( $field[ $rule ] ) && is_numeric( $field[ $rule ] ) ) {
			$result[ $rule ] = $field[ $rule ] + 0;
		}
	}
	if ( in_array( $field['type'], array( 'checkbox', 'select', 'radio' ), true ) ) {
		$result['multiple'] = wpm_connector_acf_is_list( $field );
		$result['choices']  = array();
		foreach ( array_slice( (array) $field['choices'], 0, 200, true ) as $value => $label ) {
			$result['choices'][] = array(
				'value' => (string) $value,
				'label' => is_scalar( $label ) ? wp_strip_all_tags( (string) $label ) : (string) $value,
			);
		}
	}
	return $result;
}

/**
 * The post of the request, when the connected WordPress user may edit it.
 *
 * @param WP_REST_Request $request The REST request.
 * @return WP_Post|WP_Error
 */
function wpm_connector_acf_post( WP_REST_Request $request ) {
	$auth = wpm_connector_authenticate_request( $request );
	if ( is_wp_error( $auth ) ) {
		return $auth;
	}
	if ( ! wpm_connector_acf_active() ) {
		return new WP_Error( 'wpm_acf_missing', 'Advanced Custom Fields is not active on this site.', array( 'status' => 409 ) );
	}
	$post = get_post( (int) $request->get_param( 'post_id' ) );
	if ( ! $post || in_array( $post->post_type, array( 'revision', 'attachment', 'nav_menu_item' ), true ) ) {
		return new WP_Error( 'post_not_found', 'Post not found.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'forbidden', 'The WordPress user this site is connected with may not edit this post.', array( 'status' => 403 ) );
	}
	return $post;
}

/**
 * REST endpoint: the allowed custom fields of one post.
 * Endpoint: GET /wp-json/wp-writer/v1/acf-fields/{post_id}
 *
 * @param WP_REST_Request $request The REST request.
 */
function wpm_connector_acf_get( WP_REST_Request $request ) {
	$post = wpm_connector_acf_post( $request );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$fields = array();
	foreach ( wpm_connector_acf_fields_of_post( $post ) as $field ) {
		$fields[] = wpm_connector_acf_describe( $field, $post->ID );
	}
	$allowed = wpm_connector_acf_allowed();
	return rest_ensure_response(
		array(
			'postId'     => $post->ID,
			'postType'   => $post->post_type,
			'anyAllowed' => ! empty( $allowed[ $post->post_type ] ),
			'fields'     => $fields,
		)
	);
}

/**
 * REST endpoint: change allowed custom fields of one post. Everything is checked first; one wrong value and nothing
 * is changed. Fields that are not named stay as they are.
 * Endpoint: POST /wp-json/wp-writer/v1/acf-fields/{post_id}
 * Body: { "values": { "<field key or name>": <value> }, "clear": [ "<field key or name>" ] }
 *
 * @param WP_REST_Request $request The REST request.
 */
function wpm_connector_acf_update( WP_REST_Request $request ) {
	$post = wpm_connector_acf_post( $request );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( 'trash' === $post->post_status ) {
		return new WP_Error( 'wpm_acf_trash', 'This post is in the trash. Nothing was changed.', array( 'status' => 409 ) );
	}
	$body   = $request->get_json_params();
	$values = isset( $body['values'] ) ? $body['values'] : array();
	$clear  = isset( $body['clear'] ) ? $body['clear'] : array();
	if ( ! is_array( $values ) || ! is_array( $clear ) || array_values( $clear ) !== $clear || count( array_filter( $clear, 'is_string' ) ) !== count( $clear )
		|| ( ! $values && ! $clear ) || count( $values ) + count( $clear ) > 50 ) {
		return new WP_Error( 'wpm_acf_input', 'Name between 1 and 50 fields to change. Nothing was changed.', array( 'status' => 400 ) );
	}

	$fields  = wpm_connector_acf_fields_of_post( $post );
	$changes = array();
	$errors  = array();
	$wanted  = array();
	foreach ( $values as $id => $value ) {
		$wanted[] = array( (string) $id, $value, false );
	}
	foreach ( $clear as $id ) {
		$wanted[] = array( $id, null, true );
	}
	foreach ( $wanted as $item ) {
		list( $id, $value, $empty ) = $item;

		$matches = isset( $fields[ $id ] ) ? array( $fields[ $id ] ) : array_values( wp_list_filter( $fields, array( 'name' => $id ) ) );
		if ( 1 !== count( $matches ) ) {
			$errors[ $id ] = count( $matches ) ? 'is the name of more than one field; use its key' : 'is not a field that WPWriter may use on this post';
			continue;
		}
		$field = $matches[0];
		if ( 'write' !== $field['wpm_access'] ) {
			$errors[ $id ] = 'may only be read';
		} elseif ( isset( $changes[ $field['key'] ] ) ) {
			$errors[ $id ] = 'was named twice';
		} elseif ( $empty && 'true_false' === $field['type'] ) {
			$errors[ $id ] = 'cannot be empty; set it to true or false';
		} else {
			$value = $empty ? ( wpm_connector_acf_is_list( $field ) ? array() : '' ) : wpm_connector_acf_prepare( $field, $value );
			$valid = is_wp_error( $value ) ? $value : wpm_connector_acf_validate( $field, $value );
			if ( is_wp_error( $valid ) ) {
				$errors[ $id ] = $valid->get_error_message();
			} else {
				// For a text: what was asked for, to tell when the site had to clean it.
				$asked                    = ! $empty && in_array( $field['type'], array( 'text', 'textarea' ), true ) ? (string) $item[1] : $value;
				$changes[ $field['key'] ] = array( $field, $value, $asked );
			}
		}
	}
	if ( $errors ) {
		$lines = array();
		foreach ( $errors as $id => $message ) {
			$lines[] = $id . ' ' . $message;
		}
		return new WP_Error(
			'wpm_acf_refused',
			'Nothing was changed: ' . implode( '; ', $lines ) . '.',
			array(
				'status' => 400,
				'fields' => (object) $errors,
			)
		);
	}

	$before = array();
	foreach ( $changes as $key => $change ) {
		$before[ $key ] = array( wpm_connector_acf_read( $change[0], $post->ID ), metadata_exists( 'post', $post->ID, $change[0]['name'] ) );
	}
	foreach ( $changes as $key => $change ) {
		// Like every WordPress function that saves meta, update_field() takes slashes away.
		update_field( $key, wp_slash( $change[1] ), $post->ID );
	}

	// Read all values back after the last write: a rule of the site can change them, or a save can fail.
	// ACF remembers values during a request; forget them, so that the database is read.
	if ( function_exists( 'acf_flush_value_cache' ) ) {
		foreach ( $changes as $change ) {
			acf_flush_value_cache( $post->ID, $change[0]['name'] );
		}
	}
	$results = array();
	$all     = true;
	foreach ( $changes as $key => $change ) {
		list( $field, $value, $asked ) = $change;

		$stored = get_field( $key, $post->ID, false );
		if ( is_array( $value ) ) {
			$ok = array_map( 'strval', $value ) === wpm_connector_acf_read( $field, $post->ID );
		} else {
			$ok = is_scalar( $stored ) && (string) $asked === (string) $stored;
		}
		$ok  = $ok && metadata_exists( 'post', $post->ID, $field['name'] );
		$all = $all && $ok;

		$results[] = array(
			'key'       => $key,
			'name'      => $field['name'],
			'label'     => wp_strip_all_tags( $field['label'] ),
			'before'    => $before[ $key ][0],
			'wasSaved'  => $before[ $key ][1],
			'after'     => wpm_connector_acf_read( $field, $post->ID ),
			'asWritten' => $ok,
		);
	}
	// Tells page caches that this post changed.
	clean_post_cache( $post->ID );

	return rest_ensure_response(
		array(
			'postId'       => $post->ID,
			'allAsWritten' => $all,
			'results'      => $results,
		)
	);
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'wp-writer/v1',
			'/acf-fields/(?P<post_id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'wpm_connector_acf_get',
					'permission_callback' => wpm_connector_permission( 'edit_posts' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => 'wpm_connector_acf_update',
					'permission_callback' => wpm_connector_permission( 'edit_posts' ),
				),
			)
		);
	}
);

// ─── WPWriter > Custom fields ────────────────────────────────────────────────

/**
 * True when a field group can appear on posts of this type (its other rules are checked per post, on every request).
 *
 * @param array  $group     ACF field group.
 * @param string $post_type Post type.
 * @return bool
 */
function wpm_connector_acf_group_fits( $group, $post_type ) {
	foreach ( (array) $group['location'] as $rules ) {
		$fits = ! empty( $rules );
		foreach ( (array) $rules as $rule ) {
			if ( 'post_type' === $rule['param'] ) {
				$fits = $fits && ( ( '==' === $rule['operator'] ) === ( 'all' === $rule['value'] || $rule['value'] === $post_type ) );
			} elseif ( in_array( $rule['param'], array( 'page', 'page_type', 'page_parent', 'page_template' ), true ) ) {
				$fits = $fits && ( 'page' === $post_type || is_post_type_hierarchical( $post_type ) );
			} elseif ( 'post' === $rule['param'] ) {
				$fits = $fits && 'page' !== $post_type;
			} elseif ( in_array( $rule['param'], array( 'attachment', 'taxonomy', 'comment', 'widget', 'nav_menu', 'nav_menu_item', 'user_form', 'options_page', 'block' ), true ) ) {
				$fits = false;
			}
		}
		if ( $fits ) {
			return true;
		}
	}
	return false;
}

/**
 * The field groups per post type, for the settings page.
 *
 * @return array<string,array> Post type => list of array( 'title' =>, 'fields' => ).
 */
function wpm_connector_acf_groups_by_type() {
	$result = array();
	$groups = acf_get_field_groups();
	foreach ( get_post_types( array( 'show_ui' => true ) ) as $post_type ) {
		if ( 0 === strpos( $post_type, 'acf-' ) || 0 === strpos( $post_type, 'wp_' ) || 'attachment' === $post_type ) {
			continue;
		}
		foreach ( $groups as $group ) {
			if ( ! empty( $group['active'] ) && wpm_connector_acf_group_fits( $group, $post_type ) ) {
				$result[ $post_type ][] = array(
					'title'  => $group['title'],
					'fields' => (array) acf_get_fields( $group ),
				);
			}
		}
	}
	return $result;
}

/**
 * Save the choices the administrator made for one post type.
 *
 * @param array  $groups    Field groups of this post type.
 * @param string $post_type Post type.
 * @param array  $posted    Field key => 'none', 'read' or 'write'.
 */
function wpm_connector_acf_save( $groups, $post_type, $posted ) {
	$chosen = array();
	foreach ( $groups as $group ) {
		foreach ( $group['fields'] as $field ) {
			$access = wpm_connector_acf_supported( $field ) && isset( $posted[ $field['key'] ] ) ? $posted[ $field['key'] ] : '';
			if ( in_array( $access, array( 'read', 'write' ), true ) ) {
				$chosen[ $field['key'] ] = $access;
			}
		}
	}
	$allowed = wpm_connector_acf_allowed();
	unset( $allowed[ $post_type ] );
	if ( $chosen ) {
		$allowed[ $post_type ] = $chosen;
	}
	update_option( WPM_CONNECTOR_OPTION_ACF, $allowed, false );
}

add_action(
	'admin_menu',
	function () {
		if ( wpm_connector_acf_active() ) {
			add_submenu_page(
				'wpm-connector',
				__( 'Custom fields', 'ylabs-connector-for-wpwriter' ),
				__( 'Custom fields', 'ylabs-connector-for-wpwriter' ),
				'manage_options',
				WPM_CONNECTOR_ACF_SLUG,
				'wpm_connector_acf_page'
			);
		}
	},
	30
);

/**
 * The page WPWriter > Custom fields.
 */
function wpm_connector_acf_page() {
	if ( ! current_user_can( 'manage_options' ) || ! wpm_connector_acf_active() ) {
		return;
	}
	$by_type = wpm_connector_acf_groups_by_type();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which tab is shown.
	$current = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
	if ( ! isset( $by_type[ $current ] ) ) {
		$current = (string) key( $by_type );
	}

	echo '<div class="wrap"><h1>' . esc_html__( 'Custom fields', 'ylabs-connector-for-wpwriter' ) . '</h1>';

	if ( isset( $_POST['wpm_acf_type'] ) ) {
		check_admin_referer( 'wpm_connector_acf' );
		$type = sanitize_key( wp_unslash( $_POST['wpm_acf_type'] ) );
		// The last field of the form: missing when the server cut the form off (max_input_vars).
		if ( ! isset( $by_type[ $type ], $_POST['wpm_acf_end'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The choices did not arrive complete. Nothing was saved.', 'ylabs-connector-for-wpwriter' ) . '</p></div>';
		} else {
			$posted = isset( $_POST['wpm_acf'] ) && is_array( $_POST['wpm_acf'] ) ? map_deep( wp_unslash( $_POST['wpm_acf'] ), 'sanitize_text_field' ) : array();
			wpm_connector_acf_save( $by_type[ $type ], $type, $posted );
			$current = $type;
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'ylabs-connector-for-wpwriter' ) . '</p></div>';
		}
	}

	echo '<p>' . esc_html__( 'Choose which Advanced Custom Fields you can use from ChatGPT or Claude with WPWriter. Fields you do not choose stay private: WPWriter cannot see or change them.', 'ylabs-connector-for-wpwriter' ) . '</p>';
	if ( ! $by_type ) {
		echo '<p>' . esc_html__( 'There are no field groups for posts or pages on this site yet.', 'ylabs-connector-for-wpwriter' ) . '</p></div>';
		return;
	}

	echo '<nav class="nav-tab-wrapper">';
	foreach ( array_keys( $by_type ) as $post_type ) {
		$url = add_query_arg(
			array(
				'page' => WPM_CONNECTOR_ACF_SLUG,
				'type' => $post_type,
			),
			admin_url( 'admin.php' )
		);
		echo '<a class="nav-tab' . ( $post_type === $current ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( get_post_type_object( $post_type )->labels->name ) . '</a>';
	}
	echo '</nav>';

	$allowed = wpm_connector_acf_allowed();
	$choices = array(
		'none'  => __( 'No access', 'ylabs-connector-for-wpwriter' ),
		'read'  => __( 'Read only', 'ylabs-connector-for-wpwriter' ),
		'write' => __( 'Read and change', 'ylabs-connector-for-wpwriter' ),
	);
	echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=' . WPM_CONNECTOR_ACF_SLUG . '&type=' . $current ) ) . '">';
	wp_nonce_field( 'wpm_connector_acf' );
	echo '<input type="hidden" name="wpm_acf_type" value="' . esc_attr( $current ) . '">';
	foreach ( $by_type[ $current ] as $group ) {
		echo '<h2>' . esc_html( $group['title'] ) . '</h2><table class="form-table" role="presentation"><tbody>';
		foreach ( $group['fields'] as $field ) {
			$id    = 'wpm-' . $field['key'];
			$label = '' !== $field['label'] ? wp_strip_all_tags( $field['label'] ) : $field['name'];
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			if ( wpm_connector_acf_supported( $field ) ) {
				$access = isset( $allowed[ $current ][ $field['key'] ] ) ? $allowed[ $current ][ $field['key'] ] : 'none';
				echo '<select id="' . esc_attr( $id ) . '" name="wpm_acf[' . esc_attr( $field['key'] ) . ']">';
				foreach ( $choices as $value => $text ) {
					echo '<option value="' . esc_attr( $value ) . '"' . selected( $access, $value, false ) . '>' . esc_html( $text ) . '</option>';
				}
				echo '</select>';
			} else {
				/* translators: %s: field type, for example "repeater". */
				echo '<span class="description">' . esc_html( sprintf( __( 'Not available for this field type (%s).', 'ylabs-connector-for-wpwriter' ), $field['type'] ) ) . '</span>';
			}
			echo ' <code>' . esc_html( $field['name'] ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '<input type="hidden" name="wpm_acf_end" value="1">';
	submit_button();
	echo '</form></div>';
}
