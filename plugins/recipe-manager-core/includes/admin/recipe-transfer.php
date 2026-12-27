<?php
/** Portable, versioned recipe JSON. Images and site-specific settings are excluded. */
namespace RecipeManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const RECIPE_TRANSFER_MAX_BYTES = 1048576;

/** Decode and validate the complete document without writing anything. */
function decode_recipe_transfer( $json ) {
	if ( ! is_string( $json ) || strlen( $json ) > RECIPE_TRANSFER_MAX_BYTES ) {
		return new \WP_Error( 'recipe_transfer', __( 'Choose a JSON file no larger than 1 MB.', 'recipe-manager-core' ) );
	}
	$document = json_decode( $json, true, 32 );
	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $document ) ) {
		return new \WP_Error( 'recipe_transfer', __( 'The file does not contain valid recipe JSON.', 'recipe-manager-core' ) );
	}
	if ( 'recipe-manager' !== ( $document['format'] ?? null ) || 1 !== ( $document['version'] ?? null ) ) {
		return new \WP_Error( 'recipe_transfer', __( 'Unsupported recipe format or version. Export a version 1 Recipe Manager file.', 'recipe-manager-core' ) );
	}
	$recipe = $document['recipe'] ?? null;
	if ( ! is_array( $recipe ) ) {
		return new \WP_Error( 'recipe_transfer', __( 'The recipe object is missing.', 'recipe-manager-core' ) );
	}
	$clean = array();
	foreach ( array( 'title', 'description', 'notes' ) as $key ) {
		if ( ! is_string( $recipe[ $key ] ?? null ) ) {
			return new \WP_Error( 'recipe_transfer', sprintf( __( 'The %s field must be text.', 'recipe-manager-core' ), $key ) );
		}
		$clean[ $key ] = 'title' === $key ? sanitize_text_field( $recipe[ $key ] ) : sanitize_textarea_field( $recipe[ $key ] );
	}
	if ( '' === $clean['title'] ) {
		return new \WP_Error( 'recipe_transfer', __( 'A recipe title is required.', 'recipe-manager-core' ) );
	}
	foreach ( array( 'servings', 'prep_minutes', 'cook_minutes' ) as $key ) {
		$value = $recipe[ $key ] ?? null;
		if ( ( ! is_int( $value ) && ! is_string( $value ) ) || ! preg_match( '/\A[0-9]+\z/', (string) $value )
			|| false === filter_var( (string) $value, FILTER_VALIDATE_INT ) || ( 'servings' === $key && (int) $value < 1 ) ) {
			return new \WP_Error( 'recipe_transfer', sprintf( __( 'The %s field must be a whole number (servings must be at least 1).', 'recipe-manager-core' ), $key ) );
		}
		$clean[ $key ] = (int) $value;
	}
	foreach ( array( 'ingredients', 'steps' ) as $key ) {
		$rows = $recipe[ $key ] ?? null;
		if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || count( $rows ) > 1000 ) {
			return new \WP_Error( 'recipe_transfer', sprintf( __( 'The %s field must be a list of up to 1,000 rows.', 'recipe-manager-core' ), $key ) );
		}
		$clean[ $key ] = array();
		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) ) {
				return new \WP_Error( 'recipe_transfer', sprintf( __( '%1$s row %2$d must be an object.', 'recipe-manager-core' ), $key, $index + 1 ) );
			}
			if ( 'ingredients' === $key ) {
				// JSON null means an unused measurement; the editor validator expects ''.
				foreach ( array( 'mass', 'volume', 'optional' ) as $type ) {
					$field = $type . '_quantity';
					$value = $row[ $field ] ?? '';
					$row[ $field ] = is_int( $value ) || is_float( $value ) ? (string) $value : $value;
				}
				$validated = sanitize_ingredient_rows( array( $row ) );
			} else {
				// Never use attachment IDs supplied by another installation.
				$row['image_id'] = 0;
				$validated = sanitize_instruction_rows( array( $row ) );
			}
			if ( is_wp_error( $validated ) || 1 !== count( $validated ) ) {
				$message = 'ingredients' === $key
					? __( 'Ingredient %d needs a name and at least one complete positive decimal measurement. Mass and volume units must be supported.', 'recipe-manager-core' )
					: __( 'Step %d needs instruction text and valid text labels.', 'recipe-manager-core' );
				return new \WP_Error( 'recipe_transfer', sprintf( $message, $index + 1 ) );
			}
			$clean[ $key ][] = $validated[0];
		}
	}
	return $clean;
}

/** Build only portable fields, preserving decimal strings and row order. */
function recipe_transfer_document( $post_id ) {
	$ingredients = get_post_meta( $post_id, '_rm_ingredients', true );
	$ingredients = is_array( $ingredients ) ? array_values( $ingredients ) : array();
	$units = get_units();
	foreach ( $ingredients as &$row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		// Support recipes stored before separate mass and volume measurements.
		$legacy_unit = $row['unit'] ?? '';
		$type = is_string( $legacy_unit ) ? ( $units[ $legacy_unit ]['type'] ?? '' ) : '';
		if ( in_array( $type, array( 'mass', 'volume' ), true ) && ! array_key_exists( $type . '_quantity', $row ) ) {
			$row[ $type . '_quantity' ] = $row['quantity'] ?? null;
			$row[ $type . '_unit' ] = $legacy_unit;
		}
		$row = array_intersect_key( $row, array_flip( array( 'name', 'mass_quantity', 'mass_unit', 'volume_quantity', 'volume_unit', 'optional_quantity', 'optional_unit', 'note', 'group' ) ) );
	}
	unset( $row );
	$steps = get_post_meta( $post_id, '_rm_steps', true );
	$steps = is_array( $steps ) ? array_values( $steps ) : array();
	foreach ( $steps as &$row ) {
		if ( is_array( $row ) ) {
			$row = array_intersect_key( $row, array_flip( array( 'text', 'recipe', 'group' ) ) );
		}
	}
	unset( $row );
	$recipe = array(
		'title' => get_post_field( 'post_title', $post_id, 'raw' ),
		'description' => (string) get_post_meta( $post_id, 'rm_description', true ),
		'servings' => \rm_get_recipe_servings( $post_id ),
		'prep_minutes' => \rm_recipe_meta_integer( get_post_meta( $post_id, 'rm_prep_minutes', true ) ),
		'cook_minutes' => \rm_recipe_meta_integer( get_post_meta( $post_id, 'rm_cook_minutes', true ) ),
		'notes' => (string) get_post_meta( $post_id, 'rm_notes', true ),
		'ingredients' => $ingredients,
		'steps' => $steps,
	);
	$document = array( 'format' => 'recipe-manager', 'version' => 1, 'recipe' => $recipe );
	$validated = decode_recipe_transfer( wp_json_encode( $document ) );
	if ( is_wp_error( $validated ) ) {
		return $validated;
	}
	// Export the same normalized shape the importer accepts, without image IDs.
	foreach ( $validated['steps'] as &$step ) {
		unset( $step['image_id'] );
	}
	unset( $step );
	$document['recipe'] = $validated;
	return $document;
}

function recipe_transfer_capability() {
	return get_post_type_object( 'rm_recipe' )->cap->create_posts;
}

function register_recipe_transfer_ui() {
	add_submenu_page( 'edit.php?post_type=rm_recipe', __( 'Import Recipe', 'recipe-manager-core' ), __( 'Import', 'recipe-manager-core' ), recipe_transfer_capability(), 'rm-import-recipe', __NAMESPACE__ . '\\render_recipe_import' );
	// Keep the page registered, with its entry point on the recipe list instead.
	remove_submenu_page( 'edit.php?post_type=rm_recipe', 'rm-import-recipe' );
}
add_action( 'admin_menu', __NAMESPACE__ . '\\register_recipe_transfer_ui' );

function render_recipe_import_button() {
	$screen = get_current_screen();
	if ( ! $screen || 'edit-rm_recipe' !== $screen->id || ! current_user_can( recipe_transfer_capability() ) ) {
		return;
	}
	$url = admin_url( 'edit.php?post_type=rm_recipe&page=rm-import-recipe' );
	?>
	<script>
	(function () {
		const anchor = document.querySelector('.wrap > .page-title-action') || document.querySelector('.wrap > h1');
		if (!anchor) return;
		const button = document.createElement('a');
		button.className = 'page-title-action';
		button.href = <?php echo wp_json_encode( $url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
		button.textContent = <?php echo wp_json_encode( __( 'Import Recipe', 'recipe-manager-core' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
		anchor.insertAdjacentElement('afterend', button);
	}());
	</script>
	<?php
}
add_action( 'admin_footer-edit.php', __NAMESPACE__ . '\\render_recipe_import_button' );

function register_recipe_export_box() {
	add_meta_box( 'rm-recipe-export', __( 'Export Recipe', 'recipe-manager-core' ), __NAMESPACE__ . '\\render_recipe_export', 'rm_recipe', 'side' );
}
add_action( 'add_meta_boxes_rm_recipe', __NAMESPACE__ . '\\register_recipe_export_box' );

function render_recipe_export( $post ) {
	if ( 'auto-draft' === $post->post_status ) {
		echo '<p>' . esc_html__( 'Save the recipe before exporting.', 'recipe-manager-core' ) . '</p>';
		return;
	}
	$url = wp_nonce_url( add_query_arg( array( 'action' => 'rm_export_recipe', 'recipe_id' => $post->ID ), admin_url( 'admin-post.php' ) ), 'rm_export_recipe_' . $post->ID );
	echo '<p>' . esc_html__( 'Download the last saved recipe as JSON. Images, categories, tags, and the featured setting are excluded.', 'recipe-manager-core' ) . '</p>';
	echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Export JSON', 'recipe-manager-core' ) . '</a>';
}

function handle_recipe_export() {
	$id = isset( $_GET['recipe_id'] ) && is_string( $_GET['recipe_id'] ) ? absint( $_GET['recipe_id'] ) : 0;
	if ( 'rm_recipe' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
		wp_die( esc_html__( 'You cannot export this recipe.', 'recipe-manager-core' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'rm_export_recipe_' . $id );
	$document = recipe_transfer_document( $id );
	if ( is_wp_error( $document ) ) {
		wp_die( esc_html( $document->get_error_message() ), '', array( 'back_link' => true ) );
	}
	$json = wp_json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	if ( false === $json || strlen( $json ) > RECIPE_TRANSFER_MAX_BYTES ) {
		wp_die( esc_html__( 'This recipe exceeds the 1 MB transfer limit.', 'recipe-manager-core' ) );
	}
	$filename = sanitize_title( $document['recipe']['title'] ) ?: 'recipe';
	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . substr( $filename, 0, 120 ) . '.json"' );
	header( 'X-Content-Type-Options: nosniff' );
	echo $json; // JSON download, never HTML.
	exit;
}
add_action( 'admin_post_rm_export_recipe', __NAMESPACE__ . '\\handle_recipe_export' );

/** Keep uploads outside the media library and validate before offering confirmation. */
function read_recipe_upload() {
	$file = $_FILES['recipe_json'] ?? null;
	if ( ! is_array( $file ) || UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $file['tmp_name'] ?? null )
		|| ! is_string( $file['name'] ?? null ) || 'json' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) )
		|| ! is_uploaded_file( $file['tmp_name'] ) ) {
		return new \WP_Error( 'recipe_upload', __( 'Choose a .json recipe file that uploaded successfully.', 'recipe-manager-core' ) );
	}
	$json = file_get_contents( $file['tmp_name'], false, null, 0, RECIPE_TRANSFER_MAX_BYTES + 1 );
	return decode_recipe_transfer( $json );
}

function render_recipe_import() {
	if ( ! current_user_can( recipe_transfer_capability() ) ) {
		wp_die( esc_html__( 'You cannot import recipes.', 'recipe-manager-core' ), '', array( 'response' => 403 ) );
	}
	$recipe = null;
	if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		check_admin_referer( 'rm_preview_recipe' );
		$recipe = read_recipe_upload();
	}
	echo '<div class="wrap"><h1>' . esc_html__( 'Import Recipe', 'recipe-manager-core' ) . '</h1>';
	echo '<p>' . esc_html__( 'Upload a Recipe Manager JSON file (maximum 1 MB). Import creates a new draft. Add images, categories, and tags after importing.', 'recipe-manager-core' ) . '</p>';
	if ( is_wp_error( $recipe ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $recipe->get_error_message() ) . '</p></div>';
	} elseif ( is_array( $recipe ) ) {
		$token = wp_generate_uuid4();
		$key = 'rm_import_' . get_current_user_id() . '_' . $token;
		if ( set_transient( $key, $recipe, 15 * MINUTE_IN_SECONDS ) ) {
			echo '<h2>' . esc_html__( 'Preview', 'recipe-manager-core' ) . '</h2><h3>' . esc_html( $recipe['title'] ) . '</h3>';
			echo '<p style="white-space:pre-wrap">' . esc_html( $recipe['description'] ) . '</p>';
			echo '<p>' . esc_html( sprintf( __( '%1$d servings · %2$d minutes prep · %3$d minutes cooking · %4$d ingredients · %5$d steps', 'recipe-manager-core' ), $recipe['servings'], $recipe['prep_minutes'], $recipe['cook_minutes'], count( $recipe['ingredients'] ), count( $recipe['steps'] ) ) ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="rm_import_recipe"><input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
			wp_nonce_field( 'rm_import_recipe_' . $token );
			submit_button( __( 'Create Draft', 'recipe-manager-core' ) );
			echo '</form><hr>';
		} else {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Could not prepare the preview. Please try again.', 'recipe-manager-core' ) . '</p></div>';
		}
	}
	echo '<form method="post" enctype="multipart/form-data">';
	wp_nonce_field( 'rm_preview_recipe' );
	echo '<p><label for="recipe-json">' . esc_html__( 'Recipe JSON file', 'recipe-manager-core' ) . '</label></p><input type="hidden" name="MAX_FILE_SIZE" value="' . esc_attr( RECIPE_TRANSFER_MAX_BYTES ) . '"><input type="file" id="recipe-json" name="recipe_json" accept=".json,application/json" required>';
	submit_button( __( 'Upload and Preview', 'recipe-manager-core' ) );
	echo '</form></div>';
}

/** Write a validated recipe; remove the new draft if any metadata write fails. */
function insert_transferred_recipe( $recipe ) {
	// Revalidate even when called outside the upload flow.
	$recipe = decode_recipe_transfer( wp_json_encode( array( 'format' => 'recipe-manager', 'version' => 1, 'recipe' => $recipe ) ) );
	if ( is_wp_error( $recipe ) ) {
		return $recipe;
	}
	$id = wp_insert_post( wp_slash( array( 'post_type' => 'rm_recipe', 'post_status' => 'draft', 'post_title' => $recipe['title'], 'post_author' => get_current_user_id() ) ), true );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	$fields = array(
		'rm_description' => array( 'description', 'field_6ae96f5f628d0' ),
		'rm_servings' => array( 'servings', 'field_6ae96fd437f1b' ),
		'rm_prep_minutes' => array( 'prep_minutes', 'field_6ae9700f02b9a' ),
		'rm_cook_minutes' => array( 'cook_minutes', 'field_6ae9703302b9b' ),
		'rm_notes' => array( 'notes', 'field_6ae970894a35b' ),
		'_rm_ingredients' => array( 'ingredients', '' ),
		'_rm_steps' => array( 'steps', '' ),
	);
	foreach ( $fields as $meta_key => $field ) {
		$value = $recipe[ $field[0] ];
		update_post_meta( $id, $meta_key, wp_slash( $value ) );
		$stored = get_post_meta( $id, $meta_key, true );
		$ok = is_array( $value ) ? $value === $stored : (string) $value === (string) $stored;
		if ( $ok && '' !== $field[1] ) {
			update_post_meta( $id, '_' . $meta_key, $field[1] );
			$ok = $field[1] === get_post_meta( $id, '_' . $meta_key, true );
		}
		if ( ! $ok ) {
			wp_delete_post( $id, true );
			return new \WP_Error( 'recipe_import_write', __( 'The recipe could not be saved. No draft was kept. Please try again.', 'recipe-manager-core' ) );
		}
	}
	return $id;
}

function handle_recipe_import() {
	if ( ! current_user_can( recipe_transfer_capability() ) ) {
		wp_die( esc_html__( 'You cannot import recipes.', 'recipe-manager-core' ), '', array( 'response' => 403 ) );
	}
	$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? wp_unslash( $_POST['token'] ) : '';
	if ( ! preg_match( '/\A[a-f0-9-]{36}\z/', $token ) ) {
		wp_die( esc_html__( 'Invalid import preview.', 'recipe-manager-core' ) );
	}
	check_admin_referer( 'rm_import_recipe_' . $token );
	$key = 'rm_import_' . get_current_user_id() . '_' . $token;
	$recipe = get_transient( $key );
	if ( ! is_array( $recipe ) ) {
		wp_die( esc_html__( 'This preview expired or was already imported. Upload the file again.', 'recipe-manager-core' ), '', array( 'back_link' => true ) );
	}
	delete_transient( $key );
	$id = insert_transferred_recipe( $recipe );
	if ( is_wp_error( $id ) ) {
		wp_die( esc_html( $id->get_error_message() ), '', array( 'back_link' => true ) );
	}
	wp_safe_redirect( get_edit_post_link( $id, 'raw' ) );
	exit;
}
add_action( 'admin_post_rm_import_recipe', __NAMESPACE__ . '\\handle_recipe_import' );
