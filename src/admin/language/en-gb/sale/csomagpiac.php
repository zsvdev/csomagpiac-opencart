<?php
// Heading
$_['heading_title']          = 'Csomagpiac shipments';

// Text
$_['text_menu']              = 'Csomagpiac shipments';
$_['text_panel']             = 'Csomagpiac shipment';
$_['text_list']              = 'Orders with Csomagpiac shipping';
$_['text_filter']            = 'Filter';
$_['text_all']               = '--- All ---';
$_['text_status_pending']    = 'Not shipped yet';
$_['text_status_sent']       = 'Shipped';
$_['text_status_nolabel']    = 'Data sent, no label yet';
$_['text_status_error']      = 'Failed';
$_['text_cod']               = 'COD';
$_['text_no_cod']            = 'No cash on delivery';
$_['text_no_results']        = 'No orders with Csomagpiac shipping yet.';
$_['text_demo']              = 'Test mode: the shipments are created in the Csomagpiac demo system.';
$_['text_no_token']          = 'The Csomagpiac API token is not set. <a href="%s">Open the settings</a>.';
$_['text_processing']        = 'Processing… %s / %s';
$_['text_bulk_done']         = 'Done: %s successful, %s failed.';
$_['text_select']            = 'Select at least one order.';
$_['text_confirm_delete']    = 'Delete the shipment from Csomagpiac? The label becomes invalid.';
$_['text_saved']             = 'The shipment data has been saved.';
$_['text_default_location']  = 'Default (%s)';
$_['text_account_default']   = 'Csomagpiac account default';
$_['text_method_default']    = 'Shipping method default (%s)';
$_['text_yes']               = 'Yes';
$_['text_no']                = 'No';
$_['text_auto']              = 'automatic: %s';
$_['text_box_limit']         = 'Max. %s kg per box.';
$_['text_insured_limit']     = 'Leave empty for the default (%s Ft). Maximum: %s Ft.';
$_['text_cod_help']          = 'Leave empty: the order total for cash on delivery payments (%s).';
$_['text_packages_help']     = 'Weight of each package in kg; leave empty for the order weight.';
$_['text_size_help']         = 'Leave empty for the automatic size (%s).';
$_['text_size_required']     = 'This pickup point requires the package size.';
$_['text_none_auto']         = 'none';
$_['text_notes']             = 'Csomagpiac events';
$_['text_history']           = 'Tracking events';
$_['text_history_empty']     = 'No tracking events yet.';
$_['text_rules']             = 'Parcel limits';
$_['text_no_point']          = 'No pickup point selected.';
$_['text_large_recorded']    = 'Recorded in Csomagpiac – hand it over to Pannon XP to get the label.';
$_['text_open_label']        = 'Open label';
$_['text_cm']                = 'cm';
$_['text_kg']                = 'kg';

// Picker
$_['text_picker_title']      = 'Choose a pickup point';
$_['text_choose_cta']        = 'Choose a pickup point on the map';
$_['text_change']            = 'Change';
$_['text_search']            = 'Postcode, city or address';
$_['text_search_label']      = 'Search pickup points';
$_['text_locate']            = 'My location';
$_['text_locate_error']      = 'Your location could not be determined. Search by postcode or city instead.';
$_['text_close']             = 'Close';
$_['text_loading']           = 'Loading pickup points…';
$_['text_load_error']        = 'The pickup points could not be loaded. Please try again.';
$_['text_empty']             = 'No pickup points are available for this shipping method yet.';
$_['text_no_results_points'] = 'No pickup point matches your search.';
$_['text_none_in_view']      = 'No pickup points in this area. Zoom out or search.';
$_['text_results']           = '%d results';
$_['text_in_view']           = '%d pickup points in this area';
$_['text_first_shown']       = '(first %d shown)';
$_['text_choose']            = 'Choose';
$_['text_choose_named']      = 'Choose %s';
$_['text_choose_this']       = 'Choose this point';
$_['text_show_on_map']       = 'Show %s on the map';
$_['text_selected']          = 'Selected';
$_['text_saving']            = 'Saving…';
$_['text_save_error']        = 'The pickup point could not be saved. Please try again.';
$_['text_opening_hours']     = 'Opening hours';
$_['text_closed']            = 'closed';
$_['text_day_hetfo']         = 'Monday';
$_['text_day_kedd']          = 'Tuesday';
$_['text_day_szerda']        = 'Wednesday';
$_['text_day_csutortok']     = 'Thursday';
$_['text_day_pentek']        = 'Friday';
$_['text_day_szombat']       = 'Saturday';
$_['text_day_vasarnap']      = 'Sunday';

// Entry
$_['entry_order_id']         = 'Order ID';
$_['entry_customer']         = 'Customer';
$_['entry_method']           = 'Shipping method';
$_['entry_shipment_status']  = 'Shipment';
$_['entry_status']           = 'Status';
$_['entry_identifier']       = 'Tracking number';
$_['entry_tracking']         = 'Tracking';
$_['entry_cost']             = 'Estimated cost';
$_['entry_point']            = 'Pickup point';
$_['entry_pickup_loc']       = 'Pickup address';
$_['entry_cod']              = 'Cash on delivery (Ft)';
$_['entry_insured']          = 'Insured value (Ft)';
$_['entry_automata']         = 'Hand over at a parcel locker';
$_['entry_packages']         = 'Packages (kg)';
$_['entry_package_size']     = 'Package size (cm)';
$_['entry_boxes']            = 'Boxes';
$_['entry_weight']           = 'Weight (kg)';
$_['entry_length']           = 'Length';
$_['entry_width']            = 'Width';
$_['entry_height']           = 'Height';

// Column
$_['column_order_id']        = 'Order';
$_['column_customer']        = 'Customer';
$_['column_date']            = 'Date';
$_['column_order_status']    = 'Order status';
$_['column_method']          = 'Shipping method';
$_['column_shipment']        = 'Shipment';
$_['column_total']           = 'Total';
$_['column_action']          = 'Action';
$_['column_event']           = 'Event';

// Button
$_['button_filter']          = 'Filter';
$_['button_bulk_label']      = 'Create labels';
$_['button_bulk_data']       = 'Send data only';
$_['button_bulk_print']      = 'Print labels';
$_['button_bulk_refresh']    = 'Refresh statuses';
$_['button_settings']        = 'Settings';
$_['button_save']            = 'Save';
$_['button_create_label']    = 'Create label';
$_['button_data_only']       = 'Send data only';
$_['button_finalize']        = 'Hand over to carrier and create label';
$_['button_download_label']  = 'Download label';
$_['button_refresh_status']  = 'Refresh status';
$_['button_history']         = 'Tracking events';
$_['button_delete']          = 'Delete shipment';
$_['button_change_point']    = 'Change pickup point';
$_['button_add_package']     = 'Add package';
$_['button_add_box']         = 'Add box';
$_['button_label']           = 'Label';

// Error
$_['error_permission']       = 'Warning: You do not have permission to manage Csomagpiac shipments!';
$_['error_order']            = 'The order could not be found.';
$_['error_no_labels']        = 'None of the selected orders has a label.';
