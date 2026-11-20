<?php
/**
 * Bundled adapter: Gravity Forms.
 *
 * Descriptor + GFAPI shims. Gravity Forms ships its own REST API (gf/v2),
 * but it only registers while the Forms → Settings → REST API switch is on,
 * and most sites never turn it on — so every route the surface uses is a
 * Minn shim over GFAPI (always loaded), speaking gf/v2's wire contract.
 * The surface works identically with their API on or off. Entries are
 * listed per form (tabs) with a detail view that resolves field labels
 * from the form schema, plus the full entry workflow.
 *
 * @package minn-admin
 */

defined( 'ABSPATH' ) || exit;

// Gravity Forms' reCAPTCHA secret (under both the names its versions kept it
// by), the secret its Gravity API registration signs requests with (the
// site key beside it only names the site), and every add-on's settings row
// (the Web API's private key, Twilio's auth token, Stripe's and PayPal's
// keys, a mailing service's API key), which the add-on framework names
// after the add-on.
minn_admin_secrets( 'gravityforms', array( 'options' => array( 'rg_gforms_captcha_private_key', 'rg_gforms_captcha_secret_key', 'gf_site_secret', 'gravityformsaddon_*_settings' ) ) );

add_filter( 'minn_admin_surfaces', function ( $surfaces ) {
	if ( ! class_exists( 'GFAPI' ) ) {
		return $surfaces;
	}

	// GF admins usually carry gform_full_access rather than the granular caps,
	// and only GF's own resolver maps between them — gate here, not via 'cap'.
	if ( ! GFCommon::current_user_can_any( array( 'gravityforms_view_entries', 'gform_full_access' ) ) ) {
		return $surfaces;
	}

	// Notifications are form-admin config (recipient addresses live in them),
	// so the whole view is gated on GF's edit-forms capability — evaluated
	// through GF's own resolver here at build time, because a view-level
	// `cap` runs plain current_user_can and admins hold gform_full_access,
	// not the granular caps.
	$can_edit_forms = GFCommon::current_user_can_any( array( 'gravityforms_edit_forms', 'gform_full_access' ) );

	$surfaces['gravity-forms'] = array(
		'label'      => __( 'Forms', 'minn-admin' ),
		// Shared with Fluent Forms / Elementor / WPForms adapters when present;
		// topbar becomes a provider switcher when family size > 1.
		'family'     => 'forms',
		// Entries are incoming human messages — inbox-shaped, so this family
		// claims the Workspace nav group (everything else defaults to Tools).
		'group'      => 'workspace',
		'sub'        => 'Gravity Forms',
		'plugin'     => 'gravityforms',
		'icon'       => 'inbox',
		'cap'        => 'read',
		'collection' => array(
			'viewLabel' => __( 'Entries', 'minn-admin' ),
			'route'     => 'minn-admin/v1/gf/forms/{tab}/entries',
			'allRoute'  => 'minn-admin/v1/gf/entries',
			'query'     => 'sorting[key]=date_created&sorting[direction]=DESC',
			'pageQuery' => 'paging[page_size]=25&paging[current_page]={page}',
			// The shim keeps gf/v2's contract: search criteria as a JSON
			// string; key 0 = any field.
			'search'    => array(
				'param' => 'search',
				'json'  => array( 'field_filters' => array( array( 'key' => 0, 'value' => '{q}', 'operator' => 'contains' ) ) ),
			),
			'itemsKey'  => 'entries',
			'totalKey'  => 'total_count',
			// Second list dimension beside the form tabs. Status rides
			// inside the same JSON `search` criteria the search box uses
			// (gf/v2's shape), so the json form merges with it instead of
			// clobbering the param.
			// Unread and Starred are Gravity Forms' own list views: received
			// entries narrowed by a flag (the shim below adds it).
			'filter'    => array(
				'label'   => __( 'Status', 'minn-admin' ),
				'options' => array(
					array( 'active', 'Received' ),
					array( 'unread', __( 'Unread', 'minn-admin' ) ),
					array( 'starred', __( 'Starred', 'minn-admin' ) ),
					array( 'spam', 'Spam' ),
					array( 'trash', 'Trash' ),
				),
				'param'   => 'search',
				'json'    => array( 'status' => '{v}' ),
			),
			'tabs'      => array(
				'route'    => 'minn-admin/v1/gf/forms?active=1',
				'valueKey' => 'id',
				'labelKey' => 'title',
				'allLabel' => __( 'All entries', 'minn-admin' ),
			),
			'columns'   => array(
				array( 'key' => '_summary', 'label' => __( 'Entry', 'minn-admin' ), 'format' => 'entry-summary' ),
				array( 'key' => 'starred', 'label' => '★', 'width' => '40px' ),
				// `state` is the shown status (unread, read, spam, trash), the
				// one the entry page shows; `status` stays GF's own for the
				// action gates.
				array( 'key' => 'state', 'label' => __( 'Status', 'minn-admin' ), 'format' => 'pill' ),
				// GF stores entry dates in UTC (MySQL, no zone).
				array( 'key' => 'date_created', 'label' => __( 'Date', 'minn-admin' ), 'format' => 'ago', 'utc' => true ),
			),
			'detail'    => array(
				// The shim returns the whole display model: answers with the
				// form's real field labels (in form order), then the
				// submission details — no client-side label mapping.
				'sectionsRoute' => 'minn-admin/v1/gf/entries/{id}',
				// Replying emails the submitter; Gravity Forms' own "also
				// email this note" asks for its entry-notes cap.
				'replyCap'      => 'gravityforms_edit_entry_notes',
			),
			// Entry workflow rides the properties shim (is_starred /
			// is_read / status), capability-gated the way gf/v2 gates its
			// own route (gravityforms_edit_entries via GF's resolver).
			'actions'   => array(
				array(
					'label'  => __( 'Star', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'is_starred' => 1 ),
					'when'   => array( 'key' => 'is_starred', 'equals' => '0' ),
				),
				array(
					'label'  => __( 'Unstar', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'is_starred' => 0 ),
					'when'   => array( 'key' => 'is_starred', 'equals' => '1' ),
				),
				array(
					'label'   => __( 'Resend notifications', 'minn-admin' ),
					'method'  => 'POST',
					'route'   => 'minn-admin/v1/gf/entries/{id}/notifications',
					'confirm' => __( 'Resend this entry’s notifications (all active ones for its form)?', 'minn-admin' ),
				),
				array(
					'label'  => __( 'Add note', 'minn-admin' ),
					'method' => 'POST',
					// Shimmed: gf/v2's notes POST creates the note but then 500s
					// preparing its own response (prepare_note_for_response returns
					// a WP_Error their controller set_status()es — their admin UI
					// never exercises this route). GFAPI::add_note is reliable.
					'route'  => 'minn-admin/v1/gf/entries/{id}/notes',
					'fields' => array(
						array( 'key' => 'value', 'label' => __( 'Note', 'minn-admin' ), 'type' => 'textarea', 'rows' => 3, 'placeholder' => __( 'Visible on the entry here and in Gravity Forms.', 'minn-admin' ) ),
					),
				),
				array(
					'label'   => __( 'Mark as spam', 'minn-admin' ),
					'method'  => 'PUT',
					'route'   => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'    => array( 'status' => 'spam' ),
					'confirm' => __( 'Mark this entry as spam? Find it under the Spam filter.', 'minn-admin' ),
					'danger'  => true,
					'when'    => array( 'key' => 'status', 'equals' => 'active' ),
				),
				array(
					'label'  => __( 'Not spam', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'status' => 'active' ),
					'when'   => array( 'key' => 'status', 'equals' => 'spam' ),
				),
				array(
					'label'  => __( 'Restore', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'status' => 'active' ),
					'when'   => array( 'key' => 'status', 'equals' => 'trash' ),
				),
				array(
					'label'   => __( 'Trash entry', 'minn-admin' ),
					'method'  => 'DELETE',
					'route'   => 'minn-admin/v1/gf/entries/{id}',
					'confirm' => __( 'Move this entry to trash?', 'minn-admin' ),
					'danger'  => true,
					'when'    => array( 'key' => 'status', 'equals' => 'active' ),
				),
				array(
					'label'   => __( 'Delete permanently', 'minn-admin' ),
					'method'  => 'DELETE',
					'route'   => 'minn-admin/v1/gf/entries/{id}?force=1',
					'confirm' => __( 'Delete this entry permanently? There is no undo.', 'minn-admin' ),
					'danger'  => true,
					'when'    => array( 'key' => 'status', 'equals' => 'trash' ),
				),
				array(
					'label'   => __( 'Delete permanently', 'minn-admin' ),
					'method'  => 'DELETE',
					'route'   => 'minn-admin/v1/gf/entries/{id}?force=1',
					'confirm' => __( 'Delete this entry permanently? There is no undo.', 'minn-admin' ),
					'danger'  => true,
					'when'    => array( 'key' => 'status', 'equals' => 'spam' ),
				),
			),
			'bulk'      => array(
				array(
					'label'  => __( 'Star', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'is_starred' => 1 ),
					'when'   => array( 'key' => 'is_starred', 'equals' => '0' ),
				),
				array(
					'label'  => __( 'Mark read', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'is_read' => 1 ),
					'when'   => array( 'key' => 'is_read', 'equals' => '0' ),
				),
				array(
					'label'   => __( 'Spam', 'minn-admin' ),
					'method'  => 'PUT',
					'route'   => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'    => array( 'status' => 'spam' ),
					'confirm' => __( 'Mark the selected entries as spam?', 'minn-admin' ),
					'danger'  => true,
					'when'    => array( 'key' => 'status', 'equals' => 'active' ),
				),
				array(
					'label'  => __( 'Not spam', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'status' => 'active' ),
					'when'   => array( 'key' => 'status', 'equals' => 'spam' ),
				),
				array(
					'label'  => __( 'Restore', 'minn-admin' ),
					'method' => 'PUT',
					'route'  => 'minn-admin/v1/gf/entries/{id}/properties',
					'body'   => array( 'status' => 'active' ),
					'when'   => array( 'key' => 'status', 'equals' => 'trash' ),
				),
				array(
					'label'   => __( 'Trash', 'minn-admin' ),
					'method'  => 'DELETE',
					'route'   => 'minn-admin/v1/gf/entries/{id}',
					'confirm' => __( 'Move the selected entries to trash?', 'minn-admin' ),
					'danger'  => true,
					'when'    => array( 'key' => 'status', 'equals' => 'active' ),
				),
				array(
					'label'   => __( 'Delete permanently', 'minn-admin' ),
					'method'  => 'DELETE',
					'route'   => 'minn-admin/v1/gf/entries/{id}?force=1',
					'confirm' => __( 'Delete the selected entries permanently? There is no undo.', 'minn-admin' ),
					'danger'  => true,
					'when'    => array( 'key' => 'status', 'equals' => 'trash' ),
				),
			),
		),
		// The Manage view: the forms themselves. A row opens the form builder
		// (adapters/gravity-forms-builder.php) when this Gravity Forms offers
		// its editor's save; GF's own editor stays one click away for what the
		// builder leaves to it (feeds, calculations, pricing fields).
		'manage'     => array(
			'viewLabel' => __( 'Forms', 'minn-admin' ),
			'route'     => 'minn-admin/v1/gf/forms',
			'columns'   => array(
				array( 'key' => 'title', 'label' => __( 'Form', 'minn-admin' ), 'format' => 'title' ),
				array( 'key' => 'entries', 'label' => __( 'Entries', 'minn-admin' ), 'format' => 'num' ),
				array( 'key' => 'status', 'label' => __( 'Status', 'minn-admin' ), 'format' => 'pill' ),
				array( 'key' => 'date_created', 'label' => __( 'Created', 'minn-admin' ), 'format' => 'ago', 'utc' => true ),
			),
			'detail'    => array(),
			'actions'   => array(
				array(
					'label'  => __( 'Deactivate', 'minn-admin' ),
					'method' => 'POST',
					'route'  => 'minn-admin/v1/gf/forms/{id}/active',
					'body'   => array( 'active' => false ),
					'when'   => array( 'key' => 'status', 'equals' => 'active' ),
				),
				array(
					'label'  => __( 'Activate', 'minn-admin' ),
					'method' => 'POST',
					'route'  => 'minn-admin/v1/gf/forms/{id}/active',
					'body'   => array( 'active' => true ),
					'when'   => array( 'key' => 'status', 'equals' => 'inactive' ),
				),
				array(
					'label' => __( 'Edit in Gravity Forms ↗', 'minn-admin' ),
					'href'  => admin_url( 'admin.php?page=gf_edit_forms&id={id}' ),
				),
			),
		),
	);

	// The Forms view lists every form, inactive ones included, with creation
	// dates and live entry counts. Gravity Forms registers that screen at
	// gravityforms_edit_forms and shows a view-entries-only operator nothing
	// but Entries, so the roster is not theirs to read here either. The
	// actions on the view already refuse them.
	if ( ! $can_edit_forms ) {
		unset( $surfaces['gravity-forms']['manage'] );
	} elseif ( function_exists( 'minn_admin_gfb_available' ) && minn_admin_gfb_available() ) {
		// The builder page: rows open it (the pages-vs-modals test, as with
		// ACF field groups: a form carries a whole workflow), and a new form
		// lands there too.
		$surfaces['gravity-forms']['manage']['open'] = array( 'route' => 'gravity-forms/form/{id}' );
		if ( GFCommon::current_user_can_any( array( 'gravityforms_create_form', 'gform_full_access' ) ) ) {
			$surfaces['gravity-forms']['manage']['create'] = array(
				'label'  => __( 'New form', 'minn-admin' ),
				'route'  => 'minn-admin/v1/gf/forms',
				'method' => 'POST',
				'open'   => true,
				'fields' => array(
					array( 'key' => 'title', 'label' => __( 'Title', 'minn-admin' ) ),
					array( 'key' => 'description', 'label' => __( 'Description', 'minn-admin' ), 'type' => 'textarea', 'rows' => 2, 'required' => false ),
				),
			);
		}
	}

	// The Notifications view: every notification across forms (or per form
	// via the tabs), with activate/deactivate and the daily edits (name,
	// send-to address, subject, message) through GF's own storage. NOT a
	// notification builder — routing rules, conditional logic and events
	// are GF's editor, one click away.
	if ( $can_edit_forms ) {
		// Per-form settings: the {id} in the route makes the settings view
		// ITEM-scoped — entered from a form row's "Form settings" action,
		// never from the view switcher. The schema is read from GF's own
		// Settings framework at request time (the mapper below).
		$surfaces['gravity-forms']['settings'] = array(
			'label' => __( 'Form settings', 'minn-admin' ),
			'tabs'  => array( array( 'id' => 'form', 'label' => __( 'Form settings', 'minn-admin' ) ) ),
			'route' => 'minn-admin/v1/gf/forms/{id}/settings/{tab}',
		);
		array_unshift(
			$surfaces['gravity-forms']['manage']['actions'],
			array( 'label' => __( 'Form settings', 'minn-admin' ), 'settingsItem' => true )
		);
		$gf_form_options = array();
		foreach ( GFFormsModel::get_forms( null, 'title' ) as $f ) {
			$gf_form_options[] = array( (string) $f->id, (string) $f->title );
		}
		$surfaces['gravity-forms']['views'] = array(
			array(
				'viewLabel' => __( 'Notifications', 'minn-admin' ),
				'route'     => 'minn-admin/v1/gf/forms/{tab}/notifications',
				'allRoute'  => 'minn-admin/v1/gf/notifications',
				'pageQuery' => 'per_page=25&page={page}',
				'itemsKey'  => 'items',
				'totalKey'  => 'total',
				'tabs'      => array(
					'route'    => 'minn-admin/v1/gf/forms?active=1',
					'valueKey' => 'id',
					'labelKey' => 'title',
					'allLabel' => __( 'All notifications', 'minn-admin' ),
				),
				'columns'   => array(
					array( 'key' => 'name', 'label' => __( 'Notification', 'minn-admin' ), 'format' => 'title' ),
					array( 'key' => 'form', 'label' => __( 'Form', 'minn-admin' ) ),
					array( 'key' => 'event', 'label' => __( 'Event', 'minn-admin' ) ),
					array( 'key' => 'to', 'label' => __( 'To', 'minn-admin' ) ),
					array( 'key' => 'status', 'label' => __( 'Status', 'minn-admin' ), 'format' => 'pill' ),
				),
				'detail'    => array(
					'skip' => array( 'form_id', 'nid' ),
				),
				// A row opens the notification page (adapters/gravity-forms-
				// notifications.php): recipients, sender, message, when it
				// sends, with a preview and a test send.
				'open'      => array( 'route' => 'gravity-forms/notification/{id}' ),
				'create'    => array(
					'label'  => __( 'New notification', 'minn-admin' ),
					'route'  => 'minn-admin/v1/gf/notifications/new',
					'method' => 'POST',
					'open'   => true,
					'fields' => array(
						array( 'key' => 'form', 'label' => __( 'Form', 'minn-admin' ), 'type' => 'select', 'options' => $gf_form_options ),
					),
				),
				'actions'   => array(
					array(
						'label'  => __( 'Deactivate', 'minn-admin' ),
						'method' => 'POST',
						'route'  => 'minn-admin/v1/gf/notifications/{id}/active',
						'body'   => array( 'active' => false ),
						'when'   => array( 'key' => 'status', 'equals' => 'active' ),
					),
					array(
						'label'  => __( 'Activate', 'minn-admin' ),
						'method' => 'POST',
						'route'  => 'minn-admin/v1/gf/notifications/{id}/active',
						'body'   => array( 'active' => true ),
						'when'   => array( 'key' => 'status', 'equals' => 'inactive' ),
					),
					array(
						'label' => __( 'Edit in Gravity Forms ↗', 'minn-admin' ),
						'href'  => admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview=notification&id={form_id}&nid={nid}' ),
					),
				),
			),
		);
		if ( method_exists( 'GFFormsModel', 'save_form_confirmations' ) ) {
			// What a visitor sees after submitting. A row opens the
			// confirmation page (adapters/gravity-forms-confirmations.php).
			$surfaces['gravity-forms']['views'][] = array(
				'viewLabel' => __( 'Confirmations', 'minn-admin' ),
				'route'     => 'minn-admin/v1/gf/forms/{tab}/confirmations',
				'allRoute'  => 'minn-admin/v1/gf/confirmations',
				'pageQuery' => 'per_page=25&page={page}',
				'itemsKey'  => 'items',
				'totalKey'  => 'total',
				'tabs'      => array(
					'route'    => 'minn-admin/v1/gf/forms?active=1',
					'valueKey' => 'id',
					'labelKey' => 'title',
					'allLabel' => __( 'All confirmations', 'minn-admin' ),
				),
				'columns'   => array(
					array( 'key' => 'name', 'label' => __( 'Confirmation', 'minn-admin' ), 'format' => 'title' ),
					array( 'key' => 'form', 'label' => __( 'Form', 'minn-admin' ) ),
					array( 'key' => 'type', 'label' => __( 'Type', 'minn-admin' ) ),
					array( 'key' => 'shows', 'label' => __( 'Shows', 'minn-admin' ) ),
					array( 'key' => 'when', 'label' => __( 'When', 'minn-admin' ) ),
					array( 'key' => 'status', 'label' => __( 'Status', 'minn-admin' ), 'format' => 'pill' ),
				),
				'detail'    => array(
					'skip' => array( 'form_id', 'cid', 'default', 'toggle' ),
				),
				'open'      => array( 'route' => 'gravity-forms/confirmation/{id}' ),
				'create'    => array(
					'label'  => __( 'New confirmation', 'minn-admin' ),
					'route'  => 'minn-admin/v1/gf/confirmations/new',
					'method' => 'POST',
					'open'   => true,
					'fields' => array(
						array( 'key' => 'form', 'label' => __( 'Form', 'minn-admin' ), 'type' => 'select', 'options' => $gf_form_options ),
					),
				),
				// The default confirmation is always on (it shows whenever no
				// other applies), so it offers neither switch.
				'actions'   => array(
					array(
						'label'  => __( 'Deactivate', 'minn-admin' ),
						'method' => 'POST',
						'route'  => 'minn-admin/v1/gf/confirmations/{id}/active',
						'body'   => array( 'active' => false ),
						'when'   => array( 'key' => 'toggle', 'equals' => 'deactivate' ),
					),
					array(
						'label'  => __( 'Activate', 'minn-admin' ),
						'method' => 'POST',
						'route'  => 'minn-admin/v1/gf/confirmations/{id}/active',
						'body'   => array( 'active' => true ),
						'when'   => array( 'key' => 'toggle', 'equals' => 'activate' ),
					),
					array(
						'label' => __( 'Edit in Gravity Forms ↗', 'minn-admin' ),
						'href'  => admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview=confirmation&id={form_id}&cid={cid}' ),
					),
				),
			);
		}

		// The Feeds view: every add-on integration (Twilio, Mailchimp, Zapier,
		// webhooks…) across forms, with activate/deactivate and delete through
		// GF's own model. Feed CONFIG deliberately stays on the add-on's own
		// screen — schemas lean on add-on credentials and builders, and Minn's
		// job here is visibility and the on/off switch. The view only appears
		// when a feed add-on is actually registered.
		if ( class_exists( 'GFFeedAddOn' ) && array_filter(
			GFAddOn::get_registered_addons( true ),
			function ( $a ) {
				return $a instanceof GFFeedAddOn;
			}
		) ) {
			$surfaces['gravity-forms']['views'][] = array(
				'viewLabel' => __( 'Feeds', 'minn-admin' ),
				'route'     => 'minn-admin/v1/gf/forms/{tab}/feeds',
				'allRoute'  => 'minn-admin/v1/gf/feeds',
				'pageQuery' => 'per_page=25&page={page}',
				'itemsKey'  => 'items',
				'totalKey'  => 'total',
				'tabs'      => array(
					'route'    => 'minn-admin/v1/gf/forms?active=1',
					'valueKey' => 'id',
					'labelKey' => 'title',
					'allLabel' => __( 'All feeds', 'minn-admin' ),
				),
				'columns'   => array(
					array( 'key' => 'name', 'label' => __( 'Feed', 'minn-admin' ), 'format' => 'title' ),
					array( 'key' => 'addon', 'label' => __( 'Add-on', 'minn-admin' ) ),
					array( 'key' => 'form', 'label' => __( 'Form', 'minn-admin' ) ),
					array( 'key' => 'status', 'label' => __( 'Status', 'minn-admin' ), 'format' => 'pill' ),
				),
				'detail'    => array(
					'skip' => array( 'form_id', 'slug' ),
				),
				'actions'   => array(
					array(
						'label'  => __( 'Deactivate', 'minn-admin' ),
						'method' => 'POST',
						'route'  => 'minn-admin/v1/gf/feeds/{id}/active',
						'body'   => array( 'active' => false ),
						'when'   => array( 'key' => 'status', 'equals' => 'active' ),
					),
					array(
						'label'  => __( 'Activate', 'minn-admin' ),
						'method' => 'POST',
						'route'  => 'minn-admin/v1/gf/feeds/{id}/active',
						'body'   => array( 'active' => true ),
						'when'   => array( 'key' => 'status', 'equals' => 'inactive' ),
					),
					array(
						'label'   => __( 'Delete', 'minn-admin' ),
						'method'  => 'DELETE',
						'route'   => 'minn-admin/v1/gf/feeds/{id}',
						'confirm' => __( 'Delete this feed permanently? The add-on stops running for its form.', 'minn-admin' ),
						'danger'  => true,
					),
					array(
						'label' => __( 'Edit in Gravity Forms ↗', 'minn-admin' ),
						'href'  => admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview={slug}&id={form_id}&fid={id}' ),
					),
				),
			);
		}
	}

	return $surfaces;
} );

/**
 * Shim endpoints — the surface's whole API, all over GFAPI so nothing
 * depends on GF's own REST switch. The entry DETAIL needs the form schema
 * to be readable (labels, choice text, composite fields), the forms list
 * needs is_active + entry counts, and the list/workflow shims below keep
 * gf/v2's wire contract so the descriptor reads like their API.
 */
/**
 * A sent condition with the read's fillers taken back out. The pages show a
 * condition missing its action, logic type or a rule's operator with
 * Gravity Forms' defaults (show, all, is) so they can be edited, and send
 * them back. Stored, a filler changes what the condition does: Gravity
 * Forms treats a missing logic type as never matching and a missing
 * operator as no test, and its own editors keep a missing key missing. A
 * filler sent back unchanged, where the stored condition lacks that key, is
 * dropped again. $from_rule skips the head and the rules before it, for the
 * notification and confirmation pages, whose Gravity Forms screens fill the
 * head and the first rule themselves.
 *
 * @param array|mixed $sent      The condition as sent.
 * @param array|mixed $stored    The condition as stored.
 * @param int         $from_rule The first rule to unfill.
 * @return array|mixed
 */
function minn_admin_gf_logic_unfill( $sent, $stored, $from_rule = 0 ) {
	if ( ! is_array( $sent ) || ! is_array( $stored ) ) {
		return $sent;
	}
	if ( $from_rule <= 0 ) {
		if ( ! array_key_exists( 'actionType', $stored ) && 'show' === ( $sent['actionType'] ?? null ) ) {
			unset( $sent['actionType'] );
		}
		if ( ! array_key_exists( 'logicType', $stored ) && 'all' === ( $sent['logicType'] ?? null ) ) {
			unset( $sent['logicType'] );
		}
	}
	$stored_rules = isset( $stored['rules'] ) && is_array( $stored['rules'] ) ? array_values( $stored['rules'] ) : array();
	if ( isset( $sent['rules'] ) && is_array( $sent['rules'] ) ) {
		foreach ( array_values( $sent['rules'] ) as $i => $r ) {
			$was = $stored_rules[ $i ] ?? null;
			if ( $i < $from_rule || ! is_array( $r ) || ! is_array( $was ) ) {
				continue;
			}
			$same_subject = (string) ( $was['fieldId'] ?? '' ) === (string) ( $r['fieldId'] ?? '' );
			if ( $same_subject && ! array_key_exists( 'operator', $was ) && 'is' === ( $r['operator'] ?? null ) ) {
				unset( $r['operator'] );
				$sent['rules'][ array_keys( $sent['rules'] )[ $i ] ] = $r;
			}
		}
	}
	return $sent;
}

/**
 * A condition's action and logic type as Gravity Forms'
 * sanitize_conditional_logic() leaves them: an unknown value becomes show or
 * all, and a missing one stays missing. Filled in, a missing logicType (which
 * their evaluator reads as never matching) became "all" and started sending
 * a notification, running a confirmation or hiding a field.
 *
 * @param mixed $logic The posted conditionalLogic.
 * @return array actionType and logicType, each only when sent.
 */
function minn_admin_gf_logic_head( $logic ) {
	$head = array();
	if ( is_array( $logic ) && isset( $logic['actionType'] ) ) {
		$head['actionType'] = 'hide' === $logic['actionType'] ? 'hide' : 'show';
	}
	if ( is_array( $logic ) && isset( $logic['logicType'] ) ) {
		$head['logicType'] = 'any' === $logic['logicType'] ? 'any' : 'all';
	}
	return $head;
}

/**
 * The add-on's own form-settings capability for a feed, checked the way its
 * feed list checks toggle and delete (GFFeedAddOn::current_user_can_any of
 * get_form_settings_capabilities). GF's gf/v2 gates feed writes at
 * gravityforms_edit_forms alone, but the screen an operator actually uses
 * needs the add-on's cap too, so both hold here. An unregistered add-on
 * (feed left by a deactivated plugin) falls back to the edit-forms floor.
 *
 * @param array $feed Feed row from GFAPI::get_feeds.
 * @return bool
 */
function minn_admin_gf_can_manage_feed( $feed ) {
	$slug = is_array( $feed ) && isset( $feed['addon_slug'] ) ? (string) $feed['addon_slug'] : '';
	if ( '' === $slug || ! class_exists( 'GFAddOn' ) || ! method_exists( 'GFAddOn', 'get_registered_addons' ) ) {
		return true;
	}
	try {
		$addons = GFAddOn::get_registered_addons( true, true );
	} catch ( \Throwable $e ) {
		return false; // an unanswerable gate is not an open one
	}
	if ( ! isset( $addons[ $slug ] ) || ! is_object( $addons[ $slug ] ) || ! method_exists( $addons[ $slug ], 'get_form_settings_capabilities' ) ) {
		return true;
	}
	// An empty list is the framework default, and current_user_can_any()
	// reads it as gform_full_access only, so it goes through that check too.
	$caps = $addons[ $slug ]->get_form_settings_capabilities();
	return (bool) $addons[ $slug ]->current_user_can_any( $caps );
}

/**
 * The status an entry shows, on its list row and its page alike: spam and
 * trash as they are, a received ("active") entry as unread or read, which
 * is how Gravity Forms' own list tells them apart.
 *
 * @param array $entry Entry from GFAPI.
 * @return string
 */
function minn_admin_gf_entry_state( $entry ) {
	$status = (string) rgar( $entry, 'status' );
	if ( 'active' !== $status ) {
		return $status;
	}
	return empty( $entry['is_read'] ) ? 'unread' : 'read';
}

/**
 * The star column's cell. The column contract has no blank option and the
 * default cell prints a dash for an empty value, so an unstarred row sends
 * a space, which renders as nothing.
 *
 * @param array $entry Entry from GFAPI.
 * @return string
 */
function minn_admin_gf_entry_star( $entry ) {
	return empty( $entry['is_starred'] ) ? ' ' : '★';
}

/**
 * The list row's line: the first short answers, each field read whole the
 * way the entry page reads it (get_value_export), so a name reads as one
 * name and not as its parts. Null when the form is gone (the client then
 * summarizes the raw values itself).
 *
 * @param array|false $form  Form from GFAPI.
 * @param array       $entry Entry from GFAPI.
 * @return string|null
 */
function minn_admin_gf_entry_summary( $form, $entry ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return null;
	}
	$values = array();
	foreach ( $form['fields'] as $field ) {
		if ( ! is_object( $field ) || in_array( $field->type, array( 'html', 'section', 'page', 'captcha', 'fileupload', 'password' ), true ) || minn_admin_gfn_holds_password( $field ) ) {
			continue;
		}
		$value = trim( (string) $field->get_value_export( $entry, (string) $field->id, true ) );
		if ( '' !== $value ) {
			$values[] = $value;
		}
	}
	// Long or multi-line answers belong to the entry page, not the row.
	$short = array_values( array_filter( $values, function ( $v ) {
		return false === strpos( $v, "\n" ) && mb_strlen( $v ) <= 60;
	} ) );
	$pick  = array_slice( $short ? $short : $values, 0, 3 );
	return $pick ? implode( ' · ', $pick ) : __( '(empty entry)', 'minn-admin' );
}

add_action( 'rest_api_init', function () {
	if ( ! class_exists( 'GFAPI' ) ) {
		return;
	}

	minn_admin_endpoint( 'gf/entries/(?P<id>\d+)', array(
		'methods'             => 'GET',
		'gate'                => function () {
			return GFCommon::current_user_can_any( array( 'gravityforms_view_entries', 'gform_full_access' ) );
		},
		'run'                 => function ( WP_REST_Request $request ) {
			$entry = GFAPI::get_entry( (int) Minn_Admin::path_param( $request ) );
			if ( is_wp_error( $entry ) ) {
				return new WP_Error( 'not_found', __( 'Entry not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			$form    = GFAPI::get_form( $entry['form_id'] );
			$answers = array();
			foreach ( $form['fields'] as $field ) {
				// Gravity Forms' entry screen skips password fields too: with
				// gform_encrypt_password on, the entry holds the password and
				// GFAPI hands it back decrypted. A repeater holding one goes
				// whole, as the list's does.
				if ( in_array( $field->type, array( 'html', 'section', 'page', 'captcha', 'password' ), true ) || minn_admin_gfn_holds_password( $field ) ) {
					continue;
				}
				// use_text=true resolves choice values to their labels.
				if ( 'fileupload' === $field->type && method_exists( $field, 'get_value_entry_detail' ) ) {
					// get_value_export is the CSV getter: it returns the file's real
					// stored URL. GF's entry screen calls get_value_entry_detail, which
					// routes every file through get_download_url so the location is
					// hidden behind a token -- its own docblock says the point is to
					// prevent guessing the location of OTHER files in the same form.
					// The directory hash is the only secret, so emitting one raw URL
					// exposes every upload that form ever took.
					$value = $field->get_value_entry_detail( rgar( $entry, (string) $field->id ), $entry, true, 'text' );
				} else {
					$value = $field->get_value_export( $entry, (string) $field->id, true );
				}
				if ( '' === trim( (string) $value ) ) {
					continue;
				}
				$answers[] = array(
					'label' => wp_strip_all_tags( GFCommon::get_label( $field ) ),
					'value' => $value,
					'type'  => in_array( $field->type, array( 'website', 'fileupload' ), true ) ? 'url' : $field->type,
				);
			}

			$meta   = array();
			$meta[] = array(
				'label' => __( 'Submitted', 'minn-admin' ),
				'value' => date_i18n( 'M j, Y g:i a', strtotime( get_date_from_gmt( $entry['date_created'] ) ) ),
			);
			if ( ! empty( $entry['source_url'] ) ) {
				$meta[] = array( 'label' => __( 'Source', 'minn-admin' ), 'value' => $entry['source_url'], 'type' => 'url' );
			}
			if ( ! empty( $entry['ip'] ) ) {
				$meta[] = array( 'label' => 'IP', 'value' => $entry['ip'] );
			}
			if ( ! empty( $entry['created_by'] ) ) {
				$user   = get_userdata( (int) $entry['created_by'] );
				$meta[] = array( 'label' => __( 'User', 'minn-admin' ), 'value' => $user ? $user->display_name : '#' . $entry['created_by'] );
			}
			if ( ! empty( $entry['payment_status'] ) ) {
				$meta[] = array( 'label' => __( 'Payment', 'minn-admin' ), 'value' => trim( $entry['payment_status'] . ' ' . rgar( $entry, 'payment_amount' ) ) );
			}

			// Notes (admin + notification logs). Notification notes store raw
			// HTML (<div> wrappers, a "View Email" anchor) that wp-admin
			// renders; Minn escapes detail values, so serve display-ready
			// text and surface the first link as its own url row.
			// Notes are their own GF capability: the vendor gates its Notes meta box
			// and its own notes route on gravityforms_view_entry_notes, separately from
			// viewing entries. The table also holds notification logs -- the rendered
			// outbound email body and its recipients -- so a role deliberately denied
			// that capability must not read them here.
			$can_notes = class_exists( 'GFCommon' )
				&& GFCommon::current_user_can_any( array( 'gravityforms_view_entry_notes', 'gform_full_access' ) );

			$note_rows = array();
			if ( $can_notes && class_exists( 'GFFormsModel' ) && method_exists( 'GFFormsModel', 'get_lead_notes' ) ) {
				foreach ( (array) GFFormsModel::get_lead_notes( $entry['id'] ) as $note ) {
					$raw  = (string) $note->value;
					$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $raw ) ) );
					$note_rows[] = array(
						'label' => trim( ( isset( $note->user_name ) ? $note->user_name : '' ) . ' · ' . date_i18n( 'M j, g:i a', strtotime( get_date_from_gmt( $note->date_created ) ) ), ' ·' ),
						'value' => $text,
					);
					// A shape check, not wp_http_validate_url(): that resolves
					// the host, so whoever wrote the note learned when the
					// entry was opened.
					if ( preg_match( '/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>([^<]*)</i', $raw, $m )
						&& in_array( strtolower( (string) wp_parse_url( $m[1], PHP_URL_SCHEME ) ), array( 'http', 'https' ), true )
						&& '' !== (string) wp_parse_url( $m[1], PHP_URL_HOST ) ) {
						$note_rows[] = array(
							'label' => trim( wp_strip_all_tags( $m[2] ) ) ? trim( wp_strip_all_tags( $m[2] ) ) : 'Link',
							'value' => $m[1],
							'type'  => 'url',
						);
					}
				}
			}

			// Opening the entry in Minn marks it read, exactly like opening it
			// in GF's own entries screen (same view capability gates both).
			// The entry counts as read only when GF's update landed: the item
			// below carries that state to the page's gates and the list row.
			if ( empty( $entry['is_read'] ) && GFAPI::update_entry_property( $entry['id'], 'is_read', 1 ) ) {
				$entry['is_read'] = 1;
			}

			$sections = array(
				array( 'title' => __( 'Responses', 'minn-admin' ), 'rows' => $answers ),
				array( 'title' => __( 'Submission', 'minn-admin' ), 'rows' => $meta ),
			);
			if ( $note_rows ) {
				$sections[] = array( 'title' => __( 'Notes', 'minn-admin' ), 'rows' => $note_rows );
			}

			return rest_ensure_response( array(
				// Form name only — the client entry layout promotes name/email
				// into a hero; never dump every answer into the modal title.
				'kind'     => 'entry',
				'title'    => $form['title'],
				// The list row's pill, so the two agree (GF's "active" only
				// means neither spam nor trash).
				'status'   => minn_admin_gf_entry_state( $entry ),
				'sections' => $sections,
				'adminUrl' => admin_url( 'admin.php?page=gf_entries&view=entry&id=' . $entry['form_id'] . '&lid=' . $entry['id'] ),
				// The row as the list carries it, so the entry page reached by
				// a link (no list loaded) still knows which actions apply, and
				// the cached list row takes the pill and star as they now stand.
				'item'     => array(
					'id'         => (int) $entry['id'],
					'form_id'    => (int) $entry['form_id'],
					'status'     => (string) $entry['status'],
					'is_starred' => empty( $entry['is_starred'] ) ? '0' : '1',
					'is_read'    => empty( $entry['is_read'] ) ? '0' : '1',
					'state'      => minn_admin_gf_entry_state( $entry ),
					'starred'    => minn_admin_gf_entry_star( $entry ),
				),
				// Editable answers (adapters/gravity-forms-entry-edit.php), for
				// the people who may edit entries.
				'edit'      => function_exists( 'minn_admin_gf_entry_edit_block' ) ? minn_admin_gf_entry_edit_block( $form, $entry ) : null,
				// The form's builder page, for the people who may edit forms.
				'formRoute' => function_exists( 'minn_admin_gfb_available' ) && minn_admin_gfb_available()
					&& GFCommon::current_user_can_any( array( 'gravityforms_edit_forms', 'gform_full_access' ) )
					? 'gravity-forms/form/' . (int) $entry['form_id'] : '',
			) );
		},
	) );

	minn_admin_endpoint( 'gf/entries/(?P<id>\d+)/notes', array(
		'methods'             => 'POST',
		'gate'                => function () {
			// Writing into the notes trail is its own GF capability, the same one the
			// vendor requires at both of its own write sites.
			return GFCommon::current_user_can_any( array( 'gravityforms_edit_entry_notes', 'gform_full_access' ) );
		},
		'run'                 => function ( WP_REST_Request $request ) {
			$entry = GFAPI::get_entry( (int) Minn_Admin::path_param( $request ) );
			if ( is_wp_error( $entry ) ) {
				return new WP_Error( 'not_found', __( 'Entry not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			$body  = $request->get_json_params();
			$value = sanitize_textarea_field( (string) ( isset( $body['value'] ) ? $body['value'] : '' ) );
			if ( '' === $value ) {
				return new WP_Error( 'empty_note', __( 'Write a note first.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			$user    = wp_get_current_user();
			$note_id = GFAPI::add_note( (int) $entry['id'], $user->ID, $user->display_name, $value );
			if ( is_wp_error( $note_id ) ) {
				return new WP_Error( 'note_failed', $note_id->get_error_message(), array( 'status' => 400 ) );
			}
			return rest_ensure_response( array( 'id' => $note_id ) );
		},
	) );

	/**
	 * Replace stored file URLs in an entry with Gravity Forms' tokenized ones.
	 *
	 * A fileupload field stores the file's real location, and the per-form
	 * directory hash in that path is the only thing protecting every other
	 * file the form ever accepted -- their own get_download_url docblock says
	 * it exists to stop exactly that enumeration. Their entry LIST tokenizes
	 * as well as their entry detail, so a list that answers with raw paths
	 * hands out a permanent unauthenticated URL and voids the two filters
	 * (gform_require_login_pre_download, gform_permission_granted_pre_download)
	 * a site uses to lock entry files down. The detail route below already
	 * routes through get_value_entry_detail for this reason; the list did not.
	 *
	 * @param array $entries Entries as GFAPI returned them.
	 * @return array
	 */
	$tokenize_entry_files = function ( $entries ) {
		$forms = array();
		foreach ( $entries as $i => $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['form_id'] ) ) {
				continue;
			}
			$form_id = (int) $entry['form_id'];
			if ( ! isset( $forms[ $form_id ] ) ) {
				$forms[ $form_id ] = GFAPI::get_form( $form_id );
			}
			$form = $forms[ $form_id ];
			if ( ! $form || empty( $form['fields'] ) ) {
				continue;
			}
			foreach ( $form['fields'] as $field ) {
				// A password field never leaves, as the detail route skips it:
				// with gform_encrypt_password on, GFAPI hands it back decrypted.
				// Nor does a repeater with one among its fields: its value is
				// every row's answers in one array.
				if ( minn_admin_gfn_holds_password( $field ) ) {
					foreach ( array_keys( $entries[ $i ] ) as $k ) {
						if ( (string) $k === (string) $field->id || 0 === strpos( (string) $k, $field->id . '.' ) ) {
							unset( $entries[ $i ][ $k ] );
						}
					}
					continue;
				}
				if ( 'fileupload' !== $field->type || ! method_exists( $field, 'get_value_entry_detail' ) ) {
					continue;
				}
				$key = (string) $field->id;
				if ( '' === (string) rgar( $entry, $key ) ) {
					continue;
				}
				$entries[ $i ][ $key ] = $field->get_value_entry_detail( rgar( $entry, $key ), $entry, true, 'text' );
			}
		}
		return $entries;
	};

	// ---- Entry list + workflow shims -----------------------------------
	// These mirror gf/v2's entries routes over GFAPI so the surface works
	// whether or not Gravity Forms' REST API setting is on (the setting
	// only gates their gf/v2 registration; GFAPI is always loaded). The
	// list accepts gf/v2's exact wire contract — `search` as a JSON string
	// (or array), `paging[page_size]` / `paging[current_page]`,
	// `sorting[key]` / `sorting[direction]`, default status active —
	// so the descriptor's query strings carry over unchanged. Capabilities
	// mirror gf/v2's own permission callbacks per verb, always resolved
	// through GFCommon::current_user_can_any (admins hold
	// gform_full_access, not the granular caps).
	$list_entries = function ( WP_REST_Request $request ) use ( $tokenize_entry_files ) {
		$sorting_param = $request->get_param( 'sorting' );
		$sorting       = array(
			'key'       => isset( $sorting_param['key'] ) && '' !== $sorting_param['key'] ? (string) $sorting_param['key'] : 'id',
			'direction' => isset( $sorting_param['direction'] ) && '' !== $sorting_param['direction'] ? (string) $sorting_param['direction'] : 'DESC',
		);
		$paging_param = $request->get_param( 'paging' );
		$page_size    = isset( $paging_param['page_size'] ) ? (int) $paging_param['page_size'] : 25;
		$page_size    = min( 100, max( 1, $page_size ) );
		$offset       = isset( $paging_param['current_page'] )
			? $page_size * ( max( 1, (int) $paging_param['current_page'] ) - 1 )
			: ( isset( $paging_param['offset'] ) ? max( 0, (int) $paging_param['offset'] ) : 0 );
		$search = $request->get_param( 'search' );
		if ( isset( $search ) && ! is_array( $search ) ) {
			// Their parser's exact sequence: query params arrive slashed
			// (wp_magic_quotes) and possibly still urlencoded.
			$search = json_decode( urldecode( stripslashes( (string) $search ) ), true );
		}
		$search = is_array( $search ) ? $search : array();
		if ( ! isset( $search['status'] ) ) {
			$search['status'] = 'active';
		}
		// Unread and Starred: received entries plus the flag Gravity Forms'
		// own list views add (GFEntryList::get_filter_links).
		$views = array(
			'unread'  => array( 'key' => 'is_read', 'value' => false ),
			'starred' => array( 'key' => 'is_starred', 'value' => true ),
		);
		if ( is_string( $search['status'] ) && isset( $views[ $search['status'] ] ) ) {
			$search['field_filters']   = isset( $search['field_filters'] ) && is_array( $search['field_filters'] ) ? $search['field_filters'] : array();
			$search['field_filters'][] = $views[ $search['status'] ];
			$search['status']          = 'active';
		}
		// The All route has no form in its path, and reads every form.
		$form_id = (int) Minn_Admin::path_param( $request, 'form' );
		$total   = 0;
		$entries = GFAPI::get_entries( $form_id, $search, $sorting, array( 'offset' => $offset, 'page_size' => $page_size ), $total );
		if ( is_wp_error( $entries ) ) {
			return new WP_Error( $entries->get_error_code(), $entries->get_error_message(), array( 'status' => 400 ) );
		}
		// The row's line, its pill and its star, from the raw entry.
		$forms = array();
		foreach ( $entries as $i => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$entry_form = (int) rgar( $entry, 'form_id' );
			if ( ! array_key_exists( $entry_form, $forms ) ) {
				$forms[ $entry_form ] = GFAPI::get_form( $entry_form );
			}
			$summary = minn_admin_gf_entry_summary( $forms[ $entry_form ], $entry );
			if ( null !== $summary ) {
				$entries[ $i ]['summary'] = $summary;
			}
			$entries[ $i ]['state']   = minn_admin_gf_entry_state( $entry );
			$entries[ $i ]['starred'] = minn_admin_gf_entry_star( $entry );
		}
		return rest_ensure_response( array(
			'total_count' => (int) $total,
			'entries'     => $tokenize_entry_files( $entries ),
		) );
	};
	$can_view_entries = function () {
		return GFCommon::current_user_can_any( array( 'gravityforms_view_entries', 'gform_full_access' ) );
	};
	minn_admin_endpoint( 'gf/entries', array(
		'methods'             => 'GET',
		'gate'                => $can_view_entries,
		'run'                 => $list_entries,
	) );
	minn_admin_endpoint( 'gf/forms/(?P<form>\d+)/entries', array(
		'methods'             => 'GET',
		'gate'                => $can_view_entries,
		'run'                 => $list_entries,
	) );

	// Entry workflow properties. gf/v2's own route forwards ANY key to
	// update_entry_property; this shim deliberately whitelists the three
	// the surface uses — read state, star state and status — so an
	// edit-entries user cannot write arbitrary entry columns through it.
	minn_admin_endpoint( 'gf/entries/(?P<id>\d+)/properties', array(
		'methods'             => 'PUT',
		'gate'                => function () {
			return GFCommon::current_user_can_any( array( 'gravityforms_edit_entries', 'gform_full_access' ) );
		},
		'run'                 => function ( WP_REST_Request $request ) {
			$entry = GFAPI::get_entry( (int) Minn_Admin::path_param( $request ) );
			if ( is_wp_error( $entry ) ) {
				return new WP_Error( 'not_found', __( 'Entry not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			$body    = $request->get_json_params();
			$body    = is_array( $body ) ? $body : array();
			// Their entries screen and ajax move an entry into or out of
			// Trash only for gravityforms_delete_entries (spam, read and
			// star are edit-entries work), so neither may ride this route
			// below that. Checked before any write: a refusal writes nothing.
			if ( array_key_exists( 'status', $body ) && ( 'trash' === $body['status'] || ( 'trash' === rgar( $entry, 'status' ) && 'trash' !== $body['status'] ) )
				&& ! GFCommon::current_user_can_any( array( 'gravityforms_delete_entries', 'gform_full_access' ) ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not allowed to move entries to or from the trash.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			$written = 0;
			foreach ( array( 'is_read', 'is_starred' ) as $flag ) {
				if ( array_key_exists( $flag, $body ) ) {
					$result = GFAPI::update_entry_property( (int) $entry['id'], $flag, (int) (bool) $body[ $flag ] );
					if ( is_wp_error( $result ) ) {
						return new WP_Error( 'update_failed', $result->get_error_message(), array( 'status' => 400 ) );
					}
					$written++;
				}
			}
			if ( array_key_exists( 'status', $body ) ) {
				$status = (string) $body['status'];
				if ( ! in_array( $status, array( 'active', 'spam', 'trash' ), true ) ) {
					return new WP_Error( 'bad_status', __( 'Unknown entry status.', 'minn-admin' ), array( 'status' => 400 ) );
				}
				$result = GFAPI::update_entry_property( (int) $entry['id'], 'status', $status );
				if ( is_wp_error( $result ) ) {
					return new WP_Error( 'update_failed', $result->get_error_message(), array( 'status' => 400 ) );
				}
				$written++;
			}
			if ( ! $written ) {
				return new WP_Error( 'no_properties', __( 'Nothing to update.', 'minn-admin' ), array( 'status' => 400 ) );
			}
			return rest_ensure_response( array( 'updated' => true ) );
		},
	) );

	// Trash / permanent delete, gf/v2 semantics: no force means trash (410
	// when already trashed), force means GFAPI::delete_entry for good.
	minn_admin_endpoint( 'gf/entries/(?P<id>\d+)', array(
		'methods'             => 'DELETE',
		'gate'                => function () {
			return GFCommon::current_user_can_any( array( 'gravityforms_delete_entries', 'gform_full_access' ) );
		},
		'run'                 => function ( WP_REST_Request $request ) {
			$entry = GFAPI::get_entry( (int) Minn_Admin::path_param( $request ) );
			if ( is_wp_error( $entry ) ) {
				return new WP_Error( 'not_found', __( 'Entry not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			if ( $request->get_param( 'force' ) ) {
				$result = GFAPI::delete_entry( (int) $entry['id'] );
				if ( is_wp_error( $result ) ) {
					return new WP_Error( 'delete_failed', $result->get_error_message(), array( 'status' => 400 ) );
				}
				return rest_ensure_response( array( 'deleted' => true ) );
			}
			if ( 'trash' === rgar( $entry, 'status' ) ) {
				return new WP_Error( 'already_trashed', __( 'The entry is already in the trash.', 'minn-admin' ), array( 'status' => 410 ) );
			}
			GFAPI::update_entry_property( (int) $entry['id'], 'status', 'trash' );
			return rest_ensure_response( array( 'trashed' => true ) );
		},
	) );

	// Resend every active notification for the entry's form, exactly what
	// gf/v2's notifications POST does with no _notifications filter.
	minn_admin_endpoint( 'gf/entries/(?P<id>\d+)/notifications', array(
		'methods'             => 'POST',
		'gate'                => function () {
			return GFCommon::current_user_can_any( array( 'gravityforms_edit_entries', 'gform_full_access' ) );
		},
		'run'                 => function ( WP_REST_Request $request ) {
			$entry = GFAPI::get_entry( (int) Minn_Admin::path_param( $request ) );
			if ( is_wp_error( $entry ) ) {
				return new WP_Error( 'not_found', __( 'Entry not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			$form = GFAPI::get_form( (int) $entry['form_id'] );
			if ( ! $form ) {
				return new WP_Error( 'not_found', __( 'Form not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			$sent = GFAPI::send_notifications( $form, $entry, 'form_submission' );
			return rest_ensure_response( array( 'notifications' => is_array( $sent ) ? array_values( $sent ) : array() ) );
		},
	) );
	minn_admin_endpoint( 'gf/forms', array(
		'methods'             => 'GET',
		'gate'                => function () {
			// Their Forms screen is registered at gravityforms_edit_forms.
			return GFCommon::current_user_can_any( array( 'gravityforms_edit_forms', 'gform_full_access' ) );
		},
		'run'                 => function ( WP_REST_Request $request ) {
			// ?active=1 lists active forms only — the entry/notification
			// tab semantics gf/v2/forms had (inactive forms' rows appear
			// only under All). The manage view keeps the full list.
			$active_only = (bool) $request->get_param( 'active' );
			$rows        = array();
			foreach ( GFFormsModel::get_forms( $active_only ? true : null, 'title' ) as $f ) {
				$rows[] = array(
					'id'           => (int) $f->id,
					'title'        => $f->title,
					'entries'      => (int) GFAPI::count_entries( $f->id, array( 'status' => 'active' ) ),
					'status'       => $f->is_active ? 'active' : 'inactive',
					'date_created' => $f->date_created,
				);
			}
			return rest_ensure_response( $rows );
		},
	) );

	$can_edit_forms = function () {
		return GFCommon::current_user_can_any( array( 'gravityforms_edit_forms', 'gform_full_access' ) );
	};

	// One notification row for the Notifications view. Composite id
	// "{form_id}:{notification_id}" — notification ids are uniqid() strings,
	// unique only within their form.
	$notification_row = function ( $form, $n ) {
		$to_type = isset( $n['toType'] ) && '' !== $n['toType'] ? $n['toType'] : 'email';
		$to      = '';
		if ( 'email' === $to_type ) {
			$to = (string) ( isset( $n['to'] ) ? $n['to'] : '' );
		} elseif ( 'field' === $to_type ) {
			$field = GFFormsModel::get_field( $form, isset( $n['to'] ) ? $n['to'] : 0 );
			$to    = 'Field: ' . ( $field ? wp_strip_all_tags( GFCommon::get_label( $field ) ) : '#' . ( isset( $n['to'] ) ? $n['to'] : '?' ) );
		} elseif ( 'routing' === $to_type ) {
			$rules = isset( $n['routing'] ) && is_array( $n['routing'] ) ? count( $n['routing'] ) : 0;
			/* translators: %d: number of routing rules on the notification. */
			$to    = sprintf( _n( 'Routing (%d rule)', 'Routing (%d rules)', $rules, 'minn-admin' ), $rules );
		} else {
			$to = '—';
		}
		$events = array(
			'form_submission'           => __( 'Form is submitted', 'minn-admin' ),
			'form_saved'                => __( 'Draft is saved', 'minn-admin' ),
			'form_save_email_requested' => __( 'Draft link is requested', 'minn-admin' ),
		);
		// A stored blank sends on no event; only an absent one is a submission.
		$event  = isset( $n['event'] ) ? (string) $n['event'] : 'form_submission';
		return array(
			'id'       => $form['id'] . ':' . $n['id'],
			'form_id'  => (int) $form['id'],
			'nid'      => (string) $n['id'],
			'name'     => (string) ( isset( $n['name'] ) ? $n['name'] : '' ),
			'form'     => (string) $form['title'],
			'event'    => '' === $event ? '—' : ( isset( $events[ $event ] ) ? $events[ $event ] : ucfirst( str_replace( '_', ' ', $event ) ) ),
			'to'       => $to,
			'subject'  => (string) ( isset( $n['subject'] ) ? $n['subject'] : '' ),
			'message'  => (string) ( isset( $n['message'] ) ? $n['message'] : '' ),
			'status'   => ( ! isset( $n['isActive'] ) || false !== $n['isActive'] ) ? 'active' : 'inactive',
		);
	};

	// List: one form's notifications, or every form's (the All tab).
	$list_notifications = function ( WP_REST_Request $request ) use ( $notification_row ) {
		// The All route has no form in its path, and reads every form.
		$form_id  = (int) Minn_Admin::path_param( $request, 'form' );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ?: 25 ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );
		$rows     = array();
		if ( $form_id ) {
			$form = GFAPI::get_form( $form_id );
			if ( ! $form ) {
				return new WP_Error( 'not_found', __( 'Form not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			$forms = array( $form );
		} else {
			$forms = array();
			foreach ( GFFormsModel::get_forms( null, 'title' ) as $f ) {
				$form = GFAPI::get_form( $f->id );
				if ( $form ) {
					$forms[] = $form;
				}
			}
		}
		foreach ( $forms as $form ) {
			foreach ( (array) ( isset( $form['notifications'] ) ? $form['notifications'] : array() ) as $n ) {
				if ( is_array( $n ) && isset( $n['id'] ) ) {
					$rows[] = $notification_row( $form, $n );
				}
			}
		}
		return rest_ensure_response( array(
			'items' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'total' => count( $rows ),
		) );
	};

	minn_admin_endpoint( 'gf/notifications', array(
		'methods'             => 'GET',
		'gate'                => $can_edit_forms,
		'run'                 => $list_notifications,
	) );
	minn_admin_endpoint( 'gf/forms/(?P<form>\d+)/notifications', array(
		'methods'             => 'GET',
		'gate'                => $can_edit_forms,
		'run'                 => $list_notifications,
	) );

	// Activate/deactivate through GF's own toggle (it fires their
	// gform_pre_notification_(de)activated hooks and writes their column).
	minn_admin_endpoint( 'gf/notifications/(?P<form>\d+):(?P<nid>[a-zA-Z0-9_.-]+)/active', array(
		'methods'             => 'POST',
		'gate'                => $can_edit_forms,
		'args'                => array(
			'active' => array( 'type' => 'boolean', 'required' => true ),
		),
		'run'                 => function ( WP_REST_Request $request ) {
			$result = GFFormsModel::update_notification_active( (int) Minn_Admin::path_param( $request, 'form' ), (string) Minn_Admin::path_param( $request, 'nid' ), (bool) $request['active'] );
			if ( is_wp_error( $result ) ) {
				$result->add_data( array( 'status' => 404 ) );
				return $result;
			}
			GFFormsModel::flush_current_forms();
			return rest_ensure_response( array( 'id' => Minn_Admin::path_param( $request, 'form' ) . ':' . Minn_Admin::path_param( $request, 'nid' ), 'active' => (bool) $request['active'] ) );
		},
	) );

	// Per-form settings — the GF Settings-framework mapper (schema read from
	// GFFormSettings::form_settings_fields() at request time; save is a
	// read-modify-write of the mapped keys through GFAPI::update_form).
	minn_admin_endpoint( 'gf/forms/(?P<id>\d+)/settings/(?P<tab>[a-z_-]+)', array(
		'methods'             => 'GET',
		'gate'                => $can_edit_forms,
		'run'                 => function ( WP_REST_Request $request ) {
			$form = GFAPI::get_form( (int) Minn_Admin::path_param( $request ) );
			if ( ! $form ) {
				return new WP_Error( 'not_found', __( 'Form not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			return rest_ensure_response( minn_admin_gf_form_settings_shape( $form ) );
		},
	) );

	minn_admin_endpoint( 'gf/forms/(?P<id>\d+)/settings/(?P<tab>[a-z_-]+)', array(
		'methods'             => 'POST',
		'gate'                => $can_edit_forms,
		'run'                 => 'minn_admin_gf_form_settings_save',
	) );

	minn_admin_endpoint( 'gf/forms/(?P<id>\d+)/active', array(
		'methods'             => 'POST',
		'gate'                => function () {
			return GFCommon::current_user_can_any( array( 'gravityforms_edit_forms', 'gform_full_access' ) );
		},
		'args'                => array(
			'active' => array( 'type' => 'boolean', 'required' => true ),
		),
		'run'                 => function ( WP_REST_Request $request ) {
			$id = (int) Minn_Admin::path_param( $request );
			if ( ! GFAPI::form_id_exists( $id ) ) {
				return new WP_Error( 'not_found', __( 'Form not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			GFAPI::update_forms_property( array( $id ), 'is_active', $request['active'] ? '1' : '0' );
			return rest_ensure_response( array( 'id' => $id, 'status' => $request['active'] ? 'active' : 'inactive' ) );
		},
	) );

	/* ===== Feeds: every add-on integration across forms =====
	 * GFAPI::get_feeds defaults to ACTIVE-ONLY ($is_active = true) — pass
	 * null explicitly or deactivated feeds silently vanish from the list
	 * (bit during the build). Rows resolve the add-on slug to its short
	 * title through GF's registered-addons list. Feed CONFIG stays on the
	 * add-on's own screen (schemas are add-on React/creds territory); the
	 * view is list, toggle, delete, deep link.
	 */
	$feed_addon_titles = function () {
		$out = array();
		if ( ! class_exists( 'GFAddOn' ) ) {
			return $out;
		}
		foreach ( GFAddOn::get_registered_addons( true ) as $addon ) {
			try {
				if ( is_object( $addon ) && method_exists( $addon, 'get_slug' ) ) {
					$out[ $addon->get_slug() ] = method_exists( $addon, 'get_short_title' ) ? (string) $addon->get_short_title() : (string) $addon->get_slug();
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return $out;
	};
	$list_feeds = function ( WP_REST_Request $request ) use ( $feed_addon_titles ) {
		// The All route has no form in its path, and reads every form.
		$form_id  = (int) Minn_Admin::path_param( $request, 'form' );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ?: 25 ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );
		$feeds    = GFAPI::get_feeds( null, $form_id ? $form_id : null, null, null );
		if ( is_wp_error( $feeds ) ) {
			// Their "not_found" just means zero feeds — an empty list, not an error.
			$feeds = array();
		}
		$titles = $feed_addon_titles();
		$forms  = array();
		$rows   = array();
		foreach ( (array) $feeds as $feed ) {
			$fid = (int) $feed['form_id'];
			if ( ! isset( $forms[ $fid ] ) ) {
				$form          = GFAPI::get_form( $fid );
				$forms[ $fid ] = $form ? (string) $form['title'] : ( '#' . $fid );
			}
			$slug = (string) $feed['addon_slug'];
			$meta = isset( $feed['meta'] ) && is_array( $feed['meta'] ) ? $feed['meta'] : array();
			$name = '';
			foreach ( array( 'feedName', 'feed_name', 'name' ) as $nk ) {
				if ( ! empty( $meta[ $nk ] ) && is_string( $meta[ $nk ] ) ) {
					$name = $meta[ $nk ];
					break;
				}
			}
			$rows[] = array(
				'id'      => (int) $feed['id'],
				'name'    => '' !== $name ? $name : ( ( isset( $titles[ $slug ] ) ? $titles[ $slug ] : $slug ) . ' feed' ),
				'addon'   => isset( $titles[ $slug ] ) ? $titles[ $slug ] : $slug,
				'slug'    => $slug,
				'form'    => $forms[ $fid ],
				'form_id' => $fid,
				'status'  => ! isset( $feed['is_active'] ) || (int) $feed['is_active'] ? 'active' : 'inactive',
			);
		}
		return rest_ensure_response( array(
			'items' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'total' => count( $rows ),
		) );
	};
	minn_admin_endpoint( 'gf/feeds', array(
		'methods'             => 'GET',
		'gate'                => $can_edit_forms,
		'run'                 => $list_feeds,
	) );
	minn_admin_endpoint( 'gf/forms/(?P<form>\d+)/feeds', array(
		'methods'             => 'GET',
		'gate'                => $can_edit_forms,
		'run'                 => $list_feeds,
	) );
	minn_admin_endpoint( 'gf/feeds/(?P<id>\d+)/active', array(
		'methods'             => 'POST',
		'gate'                => $can_edit_forms,
		'args'                => array(
			'active' => array( 'type' => 'boolean', 'required' => true ),
		),
		'run'                 => function ( WP_REST_Request $request ) {
			$id    = (int) Minn_Admin::path_param( $request );
			$feeds = GFAPI::get_feeds( array( $id ), null, null, null );
			if ( is_wp_error( $feeds ) || empty( $feeds ) ) {
				return new WP_Error( 'not_found', __( 'Feed not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			if ( ! minn_admin_gf_can_manage_feed( reset( $feeds ) ) ) {
				return new WP_Error( 'forbidden', __( 'You cannot manage this add-on\'s feeds.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			// GF's own property write (their model, their column).
			$ok = GFFormsModel::update_feed_property( $id, 'is_active', $request['active'] ? 1 : 0 );
			if ( ! $ok ) {
				return new WP_Error( 'toggle_failed', __( 'Gravity Forms refused the change.', 'minn-admin' ), array( 'status' => 500 ) );
			}
			return rest_ensure_response( array( 'id' => $id, 'status' => $request['active'] ? 'active' : 'inactive' ) );
		},
	) );
	minn_admin_endpoint( 'gf/feeds/(?P<id>\d+)', array(
		'methods'             => 'DELETE',
		'gate'                => $can_edit_forms,
		'run'                 => function ( WP_REST_Request $request ) {
			$id    = (int) Minn_Admin::path_param( $request );
			$feeds = GFAPI::get_feeds( array( $id ), null, null, null );
			if ( is_wp_error( $feeds ) || empty( $feeds ) ) {
				return new WP_Error( 'not_found', __( 'Feed not found.', 'minn-admin' ), array( 'status' => 404 ) );
			}
			if ( ! minn_admin_gf_can_manage_feed( reset( $feeds ) ) ) {
				return new WP_Error( 'forbidden', __( 'You cannot manage this add-on\'s feeds.', 'minn-admin' ), array( 'status' => 403 ) );
			}
			$deleted = GFAPI::delete_feed( $id );
			if ( is_wp_error( $deleted ) ) {
				$deleted->add_data( array( 'status' => 500 ) );
				return $deleted;
			}
			return rest_ensure_response( array( 'ok' => true ) );
		},
	) );
} );

/* ===== Per-form settings: the GF Settings-framework mapper =============
 *
 * GFFormSettings::form_settings_fields( $form ) is a runtime schema (the
 * same Settings-framework descriptors GF renders its own screen from), so
 * the mapper is written once against the FRAMEWORK: sections walk into
 * Minn form-engine groups, and a GF release that adds a field shows up in
 * Minn with no adapter change. Unmappable controls (schedule date-times,
 * legacy markupVersion, unknown types) count as locked with the deep link.
 */

/**
 * form_settings_fields() calls gform_tooltip(), which lives in an include
 * REST requests never load (the Settings-API lesson: load the framework's
 * own dependencies before asking it for its schema).
 */
function minn_admin_gf_settings_deps() {
	require_once GFCommon::get_base_path() . '/tooltips.php';
	require_once GFCommon::get_base_path() . '/form_settings.php';
}

/**
 * GF's own initial-values flattening (their get_initial_values is
 * private): a nested form key like save.button.text reads as
 * saveButtonText — exactly how their renderer seeds fields, so mapped
 * fields read values the same way their own screen does.
 */
function minn_admin_gf_flat_form_values( $form ) {
	$out = array();
	foreach ( $form as $key => $value ) {
		if ( in_array( $key, array( 'fields', 'notifications', 'confirmations' ), true ) ) {
			continue;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $sk => $sv ) {
				if ( is_array( $sv ) ) {
					foreach ( $sv as $tk => $tv ) {
						if ( ! is_array( $tv ) ) {
							$out[ $key . ucfirst( (string) $sk ) . ucfirst( (string) $tk ) ] = $tv;
						}
					}
				} else {
					$out[ $key . ucfirst( (string) $sk ) ] = $sv;
				}
			}
			continue;
		}
		$out[ $key ] = $value;
	}
	return $out;
}

/**
 * Walk the schema into { groups, values, spec }. `spec` is the save
 * route's whitelist (key => type/options/allow_html), derived from the
 * same walk so the schema and the write path can never drift.
 *
 * @param array $form Full form (GFAPI::get_form).
 * @return array
 */
function minn_admin_gf_map_form_settings( $form ) {
	minn_admin_gf_settings_deps();
	$flat     = minn_admin_gf_flat_form_values( $form );
	$sections = GFFormSettings::form_settings_fields( $form );
	$groups   = array();
	$values   = array();
	$spec     = array();

	// Names the generic walk must never write: markupVersion stores 1/2
	// with inverted toggle semantics (legacy forms only).
	$never = array( 'markupVersion' );

	$options_of = function ( $choices ) {
		$options = array();
		foreach ( (array) $choices as $c ) {
			if ( is_array( $c ) && array_key_exists( 'value', $c ) ) {
				$options[] = array( (string) $c['value'], (string) ( isset( $c['label'] ) ? $c['label'] : $c['value'] ) );
			}
		}
		return $options;
	};

	// Minn's showWhen is single-key; a field's LAST dependency rule is its
	// nearest parent. Empty rule values mean "parent is truthy" (GF's
	// convention for toggle parents). Multi-value rules don't map; the
	// field just always shows, which is safe (it saves fine either way).
	$show_when_of = function ( $f ) {
		if ( empty( $f['dependency']['fields'] ) || ! is_array( $f['dependency']['fields'] ) ) {
			return null;
		}
		$dep = end( $f['dependency']['fields'] );
		if ( ! is_array( $dep ) || empty( $dep['field'] ) ) {
			return null;
		}
		$vals = isset( $dep['values'] ) ? array_values( (array) $dep['values'] ) : array();
		if ( count( $vals ) > 1 ) {
			return null;
		}
		return array( 'key' => (string) $dep['field'], 'equals' => $vals ? (string) $vals[0] : true );
	};

	foreach ( $sections as $section ) {
		$fields = array();
		$locked = 0;

		$walk = function ( $list, $inherited_show ) use ( &$walk, &$fields, &$locked, &$values, &$spec, $flat, $never, $options_of, $show_when_of ) {
			foreach ( (array) $list as $f ) {
				if ( ! is_array( $f ) ) {
					continue;
				}
				$type = isset( $f['type'] ) ? (string) $f['type'] : 'text';
				if ( 'html' === $type || 'save' === $type || ! empty( $f['hidden'] ) ) {
					continue; // chrome, not settings
				}
				$name = isset( $f['name'] ) ? (string) $f['name'] : '';
				$show = $show_when_of( $f );
				if ( ! $show && $inherited_show ) {
					$show = $inherited_show;
				}
				if ( '' === $name || in_array( $name, $never, true ) ) {
					$locked++;
					continue;
				}
				$label   = isset( $f['label'] ) ? wp_strip_all_tags( (string) $f['label'] ) : $name;
				$default = isset( $f['default_value'] ) ? $f['default_value'] : null;
				$current = array_key_exists( $name, $flat ) ? $flat[ $name ] : $default;

				switch ( $type ) {
					case 'text':
						$number = isset( $f['input_type'] ) && 'number' === $f['input_type'];
						$out    = array( 'key' => $name, 'label' => $label );
						if ( $number ) {
							$out['type'] = 'number';
						}
						if ( $show ) {
							$out['showWhen'] = $show;
						}
						$fields[]        = $out;
						$values[ $name ] = $number ? (string) (int) $current : (string) $current;
						$spec[ $name ]   = array( 'type' => $number ? 'number' : 'text' );
						break;
					case 'textarea':
						$out = array( 'key' => $name, 'label' => $label, 'type' => 'textarea', 'rows' => 4 );
						if ( $show ) {
							$out['showWhen'] = $show;
						}
						$fields[]        = $out;
						$values[ $name ] = (string) $current;
						$spec[ $name ]   = array( 'type' => 'textarea', 'allow_html' => ! empty( $f['allow_html'] ) );
						break;
					case 'select':
					case 'radio':
						$options = $options_of( isset( $f['choices'] ) ? $f['choices'] : array() );
						if ( ! $options ) {
							$locked++;
							break;
						}
						$out = array( 'key' => $name, 'label' => $label, 'type' => 'select', 'options' => $options );
						if ( $show ) {
							$out['showWhen'] = $show;
						}
						$fields[]        = $out;
						$values[ $name ] = (string) $current;
						$spec[ $name ]   = array( 'type' => 'select', 'options' => wp_list_pluck( $options, 0 ) );
						break;
					case 'toggle':
						$out = array( 'key' => $name, 'label' => $label, 'type' => 'toggle' );
						if ( $show ) {
							$out['showWhen'] = $show;
						}
						$fields[]        = $out;
						$values[ $name ] = (bool) $current;
						$spec[ $name ]   = array( 'type' => 'toggle' );
						break;
					case 'checkbox':
						// GF's single-checkbox idiom is a boolean toggle whose
						// nested fields reveal when it's on.
						$choices = isset( $f['choices'] ) ? (array) $f['choices'] : array();
						if ( 1 !== count( $choices ) || ! isset( $choices[0]['name'] ) || $choices[0]['name'] !== $name ) {
							$locked++;
							break;
						}
						$out = array( 'key' => $name, 'label' => $label, 'type' => 'toggle' );
						if ( $show ) {
							$out['showWhen'] = $show;
						}
						$fields[]        = $out;
						$values[ $name ] = (bool) $current;
						$spec[ $name ]   = array( 'type' => 'toggle' );
						if ( ! empty( $f['fields'] ) ) {
							$walk( $f['fields'], array( 'key' => $name, 'equals' => true ) );
						}
						break;
					case 'text_and_select':
						// A two-control composite (limit entries count +
						// period); each input is its own Minn field.
						$text   = isset( $f['inputs']['text'] ) ? $f['inputs']['text'] : null;
						$select = isset( $f['inputs']['select'] ) ? $f['inputs']['select'] : null;
						if ( ! is_array( $text ) || empty( $text['name'] ) || ! is_array( $select ) || empty( $select['name'] ) ) {
							$locked++;
							break;
						}
						$tname  = (string) $text['name'];
						$number = isset( $text['input_type'] ) && 'number' === $text['input_type'];
						$outt   = array( 'key' => $tname, 'label' => $label );
						if ( $number ) {
							$outt['type'] = 'number';
						}
						if ( $show ) {
							$outt['showWhen'] = $show;
						}
						$fields[]         = $outt;
						$values[ $tname ] = $number ? (string) (int) ( isset( $flat[ $tname ] ) ? $flat[ $tname ] : 0 ) : (string) ( isset( $flat[ $tname ] ) ? $flat[ $tname ] : '' );
						$spec[ $tname ]   = array( 'type' => $number ? 'number' : 'text' );
						$sname            = (string) $select['name'];
						$options          = $options_of( isset( $select['choices'] ) ? $select['choices'] : array() );
						if ( $options ) {
							$outs = array( 'key' => $sname, 'label' => __( 'Period', 'minn-admin' ), 'type' => 'select', 'options' => $options );
							if ( $show ) {
								$outs['showWhen'] = $show;
							}
							$fields[]         = $outs;
							$values[ $sname ] = (string) ( isset( $flat[ $sname ] ) ? $flat[ $sname ] : '' );
							$spec[ $sname ]   = array( 'type' => 'select', 'options' => wp_list_pluck( $options, 0 ) );
						}
						break;
					default:
						// date_time (schedule), conditional-logic widgets and
						// anything GF adds later that Minn can't draw.
						$locked++;
				}
			}
		};

		$walk( isset( $section['fields'] ) ? $section['fields'] : array(), null );

		if ( $fields || $locked ) {
			$group = array(
				'title'  => isset( $section['title'] ) ? wp_strip_all_tags( (string) $section['title'] ) : '',
				'fields' => $fields,
			);
			if ( $locked ) {
				$group['locked'] = $locked;
			}
			$groups[] = $group;
		}
	}

	return array( 'groups' => $groups, 'values' => $values, 'spec' => $spec );
}

/** GET shape for the per-form settings view. */
function minn_admin_gf_form_settings_shape( $form ) {
	$mapped = minn_admin_gf_map_form_settings( $form );
	return array(
		'groups'   => $mapped['groups'],
		'values'   => $mapped['values'],
		'adminUrl' => admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview=settings&id=' . (int) $form['id'] ),
	);
}

/**
 * POST: write one form's changed settings. Generic keys coerce by their
 * own schema entry (toggles cast, selects whitelist against their own
 * choices, numbers absint — the same rules GF's save applies); the few
 * composite keys route through GF's own helpers (save-and-continue
 * activation, spam-confirmation toggle). Everything lands in one
 * GFAPI::update_form call: read-modify-write, smallest window.
 */
function minn_admin_gf_form_settings_save( WP_REST_Request $request ) {
	$form = GFAPI::get_form( (int) Minn_Admin::path_param( $request ) );
	if ( ! $form ) {
		return new WP_Error( 'not_found', __( 'Form not found.', 'minn-admin' ), array( 'status' => 404 ) );
	}
	$body = $request->get_json_params();
	$vals = isset( $body['values'] ) && is_array( $body['values'] ) ? $body['values'] : array();

	$mapped = minn_admin_gf_map_form_settings( $form );
	$spec   = $mapped['spec'];
	// Never write a key the live schema doesn't declare. With none left there
	// is nothing to change: answer with the form as stored, since a write
	// would still restamp it with the running Gravity Forms version.
	$vals = array_intersect_key( $vals, $spec );
	// A setting sent back as the read served it (a credential copy in it
	// masked) stays as stored. Form meta has no restore, so an edited one
	// still holding a mask is refused before anything is written: saved, it
	// would put the placeholder where the key was on the public form. A save
	// that changes nothing answers as stored, as above.
	foreach ( $vals as $key => $value ) {
		$kind = array( 'toggle' => 'bool', 'number' => 'number' )[ $spec[ $key ]['type'] ] ?? 'text';
		if ( array_key_exists( $key, $mapped['values'] ) && Minn_Admin::unchanged( $value, $mapped['values'][ $key ], $kind ) ) {
			unset( $vals[ $key ] );
		}
	}
	$masked = Minn_Admin_Egress::refuse_masks( $vals, array_intersect_key( $mapped['values'], $vals ) );
	if ( $masked ) {
		return $masked;
	}
	if ( ! $vals ) {
		return rest_ensure_response( minn_admin_gf_form_settings_shape( $form ) );
	}

	// Title mirrors GF's own validation: required, unique across forms
	// (their screen refuses; GFAPI would silently rename to "title(2)").
	if ( array_key_exists( 'title', $vals ) ) {
		$title = sanitize_text_field( (string) $vals['title'] );
		if ( '' === $title ) {
			return new WP_Error( 'empty_title', __( 'Give the form a title.', 'minn-admin' ), array( 'status' => 400 ) );
		}
		foreach ( GFFormsModel::get_forms() as $f ) {
			if ( (int) $f->id !== (int) $form['id'] && strtolower( $f->title ) === strtolower( $title ) ) {
				return new WP_Error( 'dup_title', __( 'Another form already uses that title.', 'minn-admin' ), array( 'status' => 400 ) );
			}
		}
		$vals['title'] = $title;
	}

	$save_enabled_before = ! empty( $form['save']['enabled'] );

	foreach ( $vals as $key => $value ) {
		$s = $spec[ $key ];
		switch ( $s['type'] ) {
			case 'toggle':
				$value = (bool) $value;
				break;
			case 'number':
				$value = absint( $value );
				break;
			case 'select':
				if ( ! in_array( (string) $value, array_map( 'strval', $s['options'] ), true ) ) {
					/* translators: 1: the rejected value, 2: the setting key. */
					return new WP_Error( 'bad_choice', sprintf( __( '"%1$s" is not one of the choices for %2$s.', 'minn-admin' ), $value, $key ), array( 'status' => 400 ) );
				}
				$value = (string) $value;
				break;
			case 'textarea':
				$value = ! empty( $s['allow_html'] ) ? minn_admin_gf_kses( (string) $value ) : sanitize_textarea_field( (string) $value );
				break;
			default:
				$value = sanitize_text_field( (string) $value );
		}
		// The composite keys write where GF's own save writes them.
		if ( 'saveEnabled' === $key ) {
			$form['save']['enabled']        = (bool) $value;
			$form['save']['button']['type'] = 'link';
		} elseif ( 'saveButtonText' === $key ) {
			$form['save']['button']['text'] = $value;
			if ( ! isset( $form['save']['button']['type'] ) ) {
				$form['save']['button']['type'] = 'link';
			}
		} else {
			$form[ $key ] = $value;
		}
	}

	// GF's own side-effect helpers, exactly where their save runs them.
	if ( isset( $vals['enableSpamConfirmation'] ) && method_exists( 'GFFormSettings', 'toggle_spam_confirmation' ) ) {
		$form = GFFormSettings::toggle_spam_confirmation( $form );
	}
	$save_enabled_after = ! empty( $form['save']['enabled'] );
	if ( $save_enabled_after !== $save_enabled_before ) {
		$form = $save_enabled_after ? GFFormSettings::activate_save( $form ) : GFFormSettings::deactivate_save( $form );
	}

	$form['version'] = GFForms::$version;
	$result          = GFAPI::update_form( $form );
	if ( is_wp_error( $result ) ) {
		$result->add_data( array( 'status' => 400 ) );
		return $result;
	}
	return rest_ensure_response( minn_admin_gf_form_settings_shape( GFAPI::get_form( (int) $form['id'] ) ) );
}

/**
 * HTML the way Gravity Forms stores it: GFCommon::maybe_wp_kses keeps it raw
 * for a caller with unfiltered_html and runs wp_kses 'post' otherwise.
 *
 * @param string $html Submitted HTML.
 * @return string
 */
function minn_admin_gf_kses( $html ) {
	if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'maybe_wp_kses' ) ) {
		return (string) GFCommon::maybe_wp_kses( (string) $html );
	}
	return current_user_can( 'unfiltered_html' ) ? (string) $html : wp_kses_post( (string) $html );
}
