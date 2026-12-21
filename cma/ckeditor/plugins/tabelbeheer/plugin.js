/**
 * Tabel bewerken: a toolbar menu button with what the table tools already offer in the context menu (rows, columns, cells,
 * table properties, delete table). The items, their commands and when they are possible come from the table and tabletools
 * plugins; this plugin only shows them in a toolbar button and gives them clearer Dutch labels (also in the context menu).
 * The icon is a Linearicons glyph in the skin (.cke_button__tabelbeheer_icon in skins/office2013_modified/editor.css): the pencil,
 * because the skin's font (library/fonts/Linearicons.ttf) holds only a part of the set.
 * No own `lang`: a plugin with `lang` left every next editor on the page 'unloaded' (see myRemoveFormat).
 */
CKEDITOR.plugins.add( 'tabelbeheer', {
	requires: 'table,tabletools,menubutton',
	init: function( editor ) {
		var LABELS = {
			tablerow: 'Rij',
			tablerow_insertBefore: 'Rij erboven invoegen',
			tablerow_insertAfter: 'Rij eronder invoegen',
			tablerow_delete: 'Rij verwijderen',
			tablecolumn: 'Kolom',
			tablecolumn_insertBefore: 'Kolom links invoegen',
			tablecolumn_insertAfter: 'Kolom rechts invoegen',
			tablecolumn_delete: 'Kolom verwijderen',
			tablecell: 'Cel',
			tablecell_insertBefore: 'Cel links invoegen',
			tablecell_insertAfter: 'Cel rechts invoegen',
			tablecell_delete: 'Cel verwijderen',
			tablecell_merge: 'Geselecteerde cellen samenvoegen',
			tablecell_merge_right: 'Samenvoegen met de cel rechts',
			tablecell_merge_down: 'Samenvoegen met de cel eronder',
			tablecell_split_horizontal: 'Splitsen in twee cellen naast elkaar',
			tablecell_split_vertical: 'Splitsen in twee cellen onder elkaar',
			tablecell_properties: 'Celeigenschappen',
			table: 'Tabeleigenschappen',
			tabledelete: 'Tabel verwijderen'
		};
		// The menu items are registered by the table plugins' init, which runs before this one (requires)
		for ( var naam in LABELS ) {
			var item = editor.getMenuItem && editor.getMenuItem( naam );
			if ( item ) item.label = LABELS[ naam ];
		}
		// Tabel verwijderen below Tabeleigenschappen, not above it
		var weg = editor.getMenuItem && editor.getMenuItem( 'tabledelete' );
		if ( weg ) weg.order = 10;

		function inTabel() {
			var path = editor.elementPath();
			return !!( path && path.contains( { td: 1, th: 1 }, 1 ) );
		}

		editor.ui.add( 'TabelBeheer', CKEDITOR.UI_MENUBUTTON, {
			label: 'Tabel bewerken: rijen, kolommen en cellen',
			toolbar: 'insert,35',
			onMenu: function() {
				if ( !inTabel() ) return null;
				return { tablerow: CKEDITOR.TRISTATE_OFF, tablecolumn: CKEDITOR.TRISTATE_OFF, tablecell: CKEDITOR.TRISTATE_OFF,
					table: CKEDITOR.TRISTATE_OFF, tabledelete: CKEDITOR.TRISTATE_OFF };
			}
		} );

		// Only usable with the cursor in a table
		editor.on( 'selectionChange', function() {
			var knop = editor.ui.instances && editor.ui.instances.TabelBeheer;
			if ( knop && knop.setState ) knop.setState( inTabel() ? CKEDITOR.TRISTATE_OFF : CKEDITOR.TRISTATE_DISABLED );
		} );
		editor.on( 'instanceReady', function() {
			var knop = editor.ui.instances && editor.ui.instances.TabelBeheer;
			if ( knop && knop.setState ) knop.setState( CKEDITOR.TRISTATE_DISABLED );
		} );
	}
} );
