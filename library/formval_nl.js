// Ensure lib_addEvent is available (normally provided by library.js)
if (typeof lib_addEvent === 'undefined') {
	var lib_addEvent = function(elm, evType, fn) {
		elm.addEventListener(evType, fn);
	};
}

// future dev: http://demos.usejquery.com/ketchup-plugin/index.html?db-skill=on&db-skill=
// also nice: http://www.useragentman.com/blog/2010/06/20/visibleif-html5-custom-data-attributes-with-javascript-make-dynamic-interactive-forms/
//
// Form level
// - data-ios-clear
// - data-show-tooltip	doet niets meer. Er zijn geen tooltips naast velden; fouten staan
//			in div.form_errors bovenaan het formulier. Het attribuut staat nog op
//			veel formulieren (het zette het vlaggetje uit) en wordt genegeerd.
//
// field level custimisation
// - data-validation-type
// - data-required -> N = niet.
// - data-length
// - data-length-max
// - data-errorypos : where to put the error caption horizontally
// 
// data-button-name         Label van de knop waarop gedrukt moet worden
// data-form-init  			Is het form al geinitialiseerd?
// data-label 	   			Gebruikersvriendelijke naam voor het veld
// data-disable-checkmark 	Indien waarde yes, dan geen checkmark tonen
// 
// future, consider using: http://jsfiddle.net/trixta/qTV3g/ 
//
var strValidationError = '';

// Naast strValidationError (die blijft, consumers geven hem door) een lijst met het
// veld erbij. Die is nodig omdat de samenvatting bovenaan het formulier per regel naar
// het bijbehorende veld moet kunnen springen — uit een aan elkaar geplakte HTML-string
// valt dat niet terug te halen. Een fout zonder veld (form_valid_add_error(null, ...))
// staat er ook in, met fld = null, zodat formulier-brede meldingen niet wegvallen.
var arrValidationErrors = [];
var form_errors_classname = 'form_errors';

if (window.addEventListener){
	window.addEventListener("load", form_init_all);
} else if (window.attachEvent){
	window.attachEvent("onload", form_init_all);
}

// Eenvoudige validatie, velden die met 'required-' beginnen zijn verplicht (of velden die in het veld Required staan, gescheiden door ; of ,)
// aanroep in form definitie => onsubmit="return form_valid(this)"
function form_valid(form) {
	var tel;
	var objfield;
	var strfieldname;
	var objFocus=null;
	var pSubmit="Verstuur";

	// Called without a form (e.g. a getElementById on an id that does not exist):
	// fall back to the last form on the page, so validation still runs.
	if (!form) {
		form = document.forms[document.forms.length - 1];
	}
	if (form){

		if (!(form.getAttribute("data-form-init"))) {
			form_init( form );
		}
		// jQuery might not be installed
		try {
			pSubmit    = jQuery(form).find("input[type=submit]").val();
		} 
		catch(e) {}
		if (pSubmit+""=="" || pSubmit+""=="undefined" ) {	
			pSubmit    = 'Verstuur';
		}		

		strValidationError='';
		arrValidationErrors=[];

		for (tel=0;tel<form.length;tel++) {
			
			objfield = form.elements[tel];
			form_set_field_label( objfield );
			// Een uitgeschakeld veld (ook in een fieldset[disabled]: een sectie die niet van toepassing is) gaat niet mee met
			// het formulier, dus het hoeft ook niet ingevuld; een oude fout erop verdwijnt.
			if (form_field_disabled( objfield )) {
				if (objfield.getAttribute && objfield.getAttribute("data-error")) form_valid_add_error( objfield, '', '' );
				continue;
			}
			if (objfield.type) {
				switch (objfield.type) {
					case 'checkbox':
					case 'radio':
						var reqAttr = (objfield.getAttribute("data-required") || '').toUpperCase();
		if (reqAttr && reqAttr !== 'N' && reqAttr !== 'FALSE' && reqAttr !== '0' && reqAttr !== 'NO') {
							strfieldname = objfield.name;
							if (!form_check_required_radio_checkbox(form,strfieldname)) {
								form_valid_add_error( objfield, '<span class="libval__strong">' + objfield.getAttribute("data-label") + '</span> is niet ' + (objfield.type=='checkbox'?'aangevinkt':'geselecteerd'), (objfield.type=='checkbox' ? 'Veld is niet aangevinkt':'Geen waarde geselecteerd') );
								if (!objFocus) {objFocus = objfield}
							} else {
								form_valid_add_error( objfield, '','');
							}
							// skip all other instances of this element
							if (tel+1<form.length) {
								while (form[tel].name.toLowerCase()==strfieldname.toLowerCase() && tel+1<form.length) tel++;
							}
							// skip back; als het niet de laatste is...
							if (!(form[tel].name.toLowerCase()==strfieldname.toLowerCase() && tel+1==form.length)) tel--;
						}
						break; 
						
					default:
						if (!(form_valid_field( objfield ))) {
							if (!objFocus) {objFocus = objfield}
						}
					
				}
			}

		}
		
		if (objFocus) {
			form_field_show_error( objFocus );
			form_field_reveal( objFocus );
		}

		
		// custom form level validation indicated by data-validation on the form element		
		var sFormValidate = form.getAttribute("data-validation");
		if (sFormValidate) {
			eval(sFormValidate);
		}
		var sButtonName = form.getAttribute("data-button-name");
		if (sButtonName) {
			pSubmit=sButtonName;
		}

		// process it
		if (strValidationError=='') {
			form_errors_clear( form );
			if (document.all) {
				for (tel=0;tel<form.length;tel++) {
					objfield=form[tel];
					if (objfield.type=="submit"||objfield.type=="button")  
						objfield.disabled = true;
				} 
			}
			return true;
		} else {
			form_valid_report( strValidationError, pSubmit, form )
			return false;
		}
	} else {
		console.error("Form_valid : invalid form parameter")
	}
}

//
//	Overridable function to report all errors on form-level
//
//	Zet de fouten in een div.form_errors bovenaan het formulier zelf, in plaats van in
//	een dialoog die je moet wegklikken voordat je kunt aanpassen. Elke regel springt naar
//	zijn veld. Zonder formulier (een oudere aanroeper die het derde argument niet
//	meegeeft) valt hij terug op de dialoog, zodat de melding nooit verdwijnt.
//
function form_valid_report( strValidErrors, strSubmitButton, form) {
	if (form && form_errors_render( form )) {
		return;
	}
	// Elke fout is een regel die eindigt op <br/> (form_valid_add_error); de kop telt ze voor enkel- of meervoud.
	var aantal = String(strValidErrors || '').split(/<br\s*\/?>/i).filter(function (r) { return r.replace(/<[^>]+>/g, '').trim() !== ''; }).length;
	var kop = form_errors_kop( aantal );
	if (typeof libAlert === 'function') {
		libAlert(kop+'<br><br>'+strValidErrors, { title: 'Het formulier is niet compleet', type: 'warning', html: true });
	} else {
		(window.modal_alert || window.alert)(kop+'\n\n'+String(strValidErrors).replace(/<br\s*\/?>/gi, '\n').replace(/<[^>]+>/g, ''));
	}
}

//
//	De kop boven de opsomming, in het meldingsvlak en in de terugval-melding: enkelvoud bij één fout.
//
function form_errors_kop( aantal ) {
	return aantal === 1 ? 'Het volgende veld behoeft nog aandacht:' : 'De volgende velden behoeven nog aandacht:';
}

//
//	Het vlak met de opsomming (div.form_errors) maakt de validatie zelf aan en haalt het weer weg: er staat niets voor klaar
//	in de pagina. Het komt boven de rij van het eerste invoerveld (form_errors_plaats), over de volle breedte van het
//	formulier: onder de uitleg en kopjes, boven label en veld.
//
function form_errors_is_box( elt ) {
	return !!(elt && elt.className !== undefined && (' '+elt.className+' ').indexOf(' '+form_errors_classname+' ')>-1);
}
function form_errors_find( form ) {
	if (!form || !form.getElementsByTagName) return null;
	// Een vlak dat buiten het formulier staat (bij velden met form="…", zie form_errors_plaats): het formulier onthoudt het.
	if (form.formval_vlak && form.formval_vlak.parentNode && document.documentElement.contains( form.formval_vlak )) return form.formval_vlak;
	var kandidaten = form.getElementsByTagName('div');
	for (var t=0; t<kandidaten.length; t++) {
		if (form_errors_is_box( kandidaten[t] )) {
			return kandidaten[t];
		}
	}
	return null;
}

//
//	Staat het vlak er? Alleen dan werken blur en klik het bij: tijdens het eerste invullen hoort er nog niets te verschijnen.
//
function form_errors_active( form ) {
	return !!form_errors_find( form );
}

//
//	Haal het vlak weg (formulier is in orde), met de tabelrij die er voor gemaakt was.
//
function form_errors_clear( form ) {
	var box = form_errors_find( form );
	if (!box) return;
	var weg = box;
	var cel = box.parentNode;
	if (cel && cel.parentNode && (' '+cel.parentNode.className+' ').indexOf(' '+form_errors_classname+'__rij ')>-1) weg = cel.parentNode;
	if (weg.parentNode) weg.parentNode.removeChild( weg );
	form.formval_vlak = null;
}

//
//	Is dit een invoerveld dat iemand kan invullen (geen verborgen veld, knop, fieldset; niet uitgeschakeld of verborgen)?
//
function form_errors_invoerveld( el ) {
	if (!el || !el.tagName) return false;
	var tag = el.tagName.toUpperCase();
	if (tag=='FIELDSET' || tag=='OUTPUT' || tag=='OBJECT' || tag=='BUTTON') return false;
	var type = (el.type || '').toLowerCase();
	if (type=='hidden' || type=='button' || type=='submit' || type=='reset' || type=='image') return false;
	if (form_field_disabled( el )) return false;
	for (var p = el; p && p.getAttribute; p = p.parentNode) {
		if (p.hasAttribute('hidden')) return false;
	}
	return true;
}

//
//	Zet het vlak boven de rij van het eerste invoerveld. Het eerste dat zichtbaar is (staat het formulier in tabbladen, dan
//	het eerste veld van het tabblad dat open staat); zonder opmaakgegevens het eerste invoerveld.
//	 - Staat het veld in een tabelrij: een eigen rij ervoor (tr.form_errors__rij), met één cel over alle kolommen.
//	 - Anders: vóór het grootste blok rond het veld dat geen ander invoerveld bevat (de regel met label en veld); staat
//	   het veld los in het formulier, dan vóór zijn label.
//	 - Geen invoerveld: bovenaan het formulier.
//
function form_errors_plaats( form, box ) {
	var velden = [];
	for (var t=0; t<form.elements.length; t++) {
		if (form_errors_invoerveld( form.elements[t] )) velden.push( form.elements[t] );
	}
	var veld = null;
	for (var v=0; v<velden.length && !veld; v++) {
		if (velden[v].getClientRects && velden[v].getClientRects().length) veld = velden[v];
	}
	if (!veld) veld = velden[0] || null;
	if (!veld) {
		form.insertBefore( box, form.firstChild );
		return;
	}

	// In een tabelrij (binnen dit formulier): een rij ervoor over de volle breedte.
	for (var p = veld.parentNode; p && p !== form; p = p.parentNode) {
		if (p.tagName && p.tagName.toUpperCase()=='TR') {
			var kolommen = 0;
			for (var c=0; c<p.cells.length; c++) kolommen += (p.cells[c].colSpan || 1);
			var rij = document.createElement('tr');
			rij.className = form_errors_classname + '__rij';
			var cel = document.createElement('td');
			cel.colSpan = Math.max( kolommen, 1 );
			cel.appendChild( box );
			rij.appendChild( cel );
			p.parentNode.insertBefore( rij, p );
			return;
		}
	}

	// Anders: het blok rond het veld zonder andere invoervelden (radio's en vinkjes met dezelfde naam tellen als één veld).
	// Staat het veld buiten het formulier (form="…"), dan is het formulier geen voorouder en telt elk ander bedieningselement
	// (ook een knop of een veld van een ander formulier) als grens; anders klimt het blok door tot de hele pagina.
	var buiten = !form.contains( veld );
	function andersVeld( blok ) {
		for (var a=0; a<velden.length; a++) {
			var el = velden[a];
			if (el !== veld && !(veld.name && el.name === veld.name) && blok.contains( el )) return true;
		}
		if (buiten && blok.querySelectorAll) {
			var bediening = blok.querySelectorAll('input, select, textarea, button');
			for (var b=0; b<bediening.length; b++) {
				var be = bediening[b];
				if (be !== veld && !veld.contains( be ) && (be.type || '').toLowerCase() != 'hidden' && !(veld.name && be.name === veld.name)) return true;
			}
		}
		return false;
	}
	var anker = veld;
	var top = veld.ownerDocument ? veld.ownerDocument.body : null;
	while (anker.parentNode && anker.parentNode !== form && anker.parentNode !== top && anker.parentNode.nodeType === 1 && !andersVeld( anker.parentNode )) {
		anker = anker.parentNode;
	}
	// Een los label vlak vóór het veld hoort bij de rij.
	var vorige = anker.previousElementSibling;
	if (vorige && vorige.tagName && vorige.tagName.toUpperCase()=='LABEL' && !andersVeld( vorige )) anker = vorige;
	anker.parentNode.insertBefore( box, anker );
}

//
//	Fouten van de server in dezelfde opsomming (een formulier dat met fetch/$.ajax bewaart en
//	een antwoord met fouten terugkrijgt). fouten: { veldnaam: 'melding', ... }, of met meer meldingen
//	voor één veld { veldnaam: ['melding 1', 'melding 2'] } (elke melding een regel); een sleutel die
//	geen veld van het formulier is (of '') komt als regel zonder veld in de lijst. De melding
//	is tekst, geen HTML. Begint hij met de naam van het veld (de standaardtekst "Naam is niet
//	ingevuld."), dan komt die naam er niet nog eens voor. Geeft de div terug (null als er niets
//	te melden is).
//
//	    form_errors_show(form, j.fouten);
//
function form_errors_show( form, fouten ) {
	if (!form) return null;
	if (!(form.getAttribute("data-form-init"))) form_init( form );
	strValidationError = '';
	arrValidationErrors = [];
	var objFocus = null;
	for (var t=0; t<form.length; t++) {
		var f = form.elements[t];
		if (f && f.getAttribute && f.getAttribute('data-error')) form_valid_add_error( f, '', '' );
	}
	// Een veld met meer meldingen: { veld: ['melding 1', 'melding 2'] }; elke melding een eigen regel.
	var paren = [];
	for (var sleutel in (fouten || {})) {
		if (!Object.prototype.hasOwnProperty.call(fouten, sleutel) || !fouten[sleutel]) continue;
		var waarden = Object.prototype.toString.call(fouten[sleutel])==='[object Array]' ? fouten[sleutel] : [fouten[sleutel]];
		for (var w=0; w<waarden.length; w++) { if (waarden[w]) paren.push([sleutel, waarden[w]]); }
	}
	for (var pi=0; pi<paren.length; pi++) {
		var naam = paren[pi][0], melding = String(paren[pi][1]);
		var tekst = melding.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
		// Een groep vinkjes heet in PHP-stijl naam[]; de server meldt hem als naam.
		var fld = naam ? (form.elements[naam] || form.elements[naam + '[]']) : null;
		if (fld && !fld.getAttribute && fld.length) fld = fld[0];   // radiogroep: het eerste rondje
		if (fld && fld.getAttribute) {
			form_set_field_label( fld );
			// Begint de melding al met de naam van het veld ("Achternaam is niet ingevuld.", de standaardtekst), dan niet nog eens
			// de naam ervoor; anders "Naam: melding".
			var lbl = fld.getAttribute('data-label') || '';
			var lblHtml = lbl.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
			var html = (lbl && tekst.toLowerCase().indexOf( lblHtml.toLowerCase() + ' ' )===0)
				? '<span class="libval__strong">' + tekst.substring(0, lblHtml.length) + '</span>' + tekst.substring(lblHtml.length)
				: '<span class="libval__strong">' + lblHtml + '</span>: ' + tekst;
			form_valid_add_error( fld, html, melding );
			if (!objFocus) objFocus = fld;
		} else {
			form_valid_add_error( null, tekst, melding );
		}
	}
	var box = form_errors_render( form );
	if (objFocus) form_field_reveal( objFocus );
	return box;
}

//
//	Het formulier van een veld. Een webcomponent (lib-datepicker ...) heeft niet altijd een eigenschap form.
//
function form_field_form( fld ) {
	if (!fld) return null;
	if (fld.form) return fld.form;
	for (var p = fld.parentNode; p; p = p.parentNode) {
		if (p.tagName && p.tagName.toUpperCase()=='FORM') return p;
	}
	return null;
}

//
//	Bouw het vlak met de opsomming (of werk het bij). Geeft de div terug, of null als er niets te melden is (dan is de div
//	ook weg). Met bijwerken (na het verlaten van een veld, zie form_field_blur): alleen de regels van herstelde velden
//	weghalen, en met de laatste regel het hele vlak; geen regels erbij. Tijdens een muisklik wacht dat tot de klik voorbij is:
//	het vlak staat boven de velden, dus anders schuift de knop weg tussen indrukken en loslaten en gaat de klik verloren.
//
var form_errors_muis = false, form_errors_wachtend = [];
function form_errors_muis_los() {
	setTimeout( function() {
		var wachtend = form_errors_wachtend;
		form_errors_muis = false;
		form_errors_wachtend = [];
		for (var w=0; w<wachtend.length; w++) form_errors_render( wachtend[w], true );
	}, 0 );
}
if (document.addEventListener) {
	document.addEventListener( 'mousedown', function() { form_errors_muis = true; }, true );
	document.addEventListener( 'mouseup', form_errors_muis_los, true );
	document.addEventListener( 'dragend', form_errors_muis_los, true );
}

//	De kop boven de regels: enkel- of meervoud naar het aantal velden. Een veld met twee meldingen is één veld; een fout zonder veld telt los.
function form_errors_koptekst( regels ) {
	var gezien = [], aantalVelden = 0;
	for (var g=0; g<regels.length; g++) {
		if (regels[g].fld) {
			if (gezien.indexOf( regels[g].fld ) > -1) continue;
			gezien.push( regels[g].fld );
		}
		aantalVelden++;
	}
	return form_errors_kop( aantalVelden );
}

function form_errors_render( form, bijwerken ) {
	if (!form) return null;

	if (bijwerken) {
		var bestaand = form_errors_find( form );
		if (bestaand) {
			if (form_errors_muis) {
				if (form_errors_wachtend.indexOf( form ) < 0) form_errors_wachtend.push( form );
				return bestaand;
			}
			var lis = bestaand.getElementsByTagName('li'), over = [];
			for (var b=lis.length-1; b>=0; b--) {
				var p = lis[b].formval_post;
				if (p && p.fld && !form_field_heeft_fout( p.fld, p.html )) {
					// Is het veld nog fout, maar om een andere reden (eerst leeg, nu een ongeldig adres), dan zegt de regel dat.
					var nieuw = (p.fld.formval_fouten || []).filter( function( html ) {
						return html && !Array.prototype.some.call( lis, function( li ) { return li.formval_post && li.formval_post.fld === p.fld && li.formval_post.html === html; } );
					} )[0];
					if (!nieuw) {
						lis[b].parentNode.removeChild( lis[b] );
						continue;
					}
					p = { fld: p.fld, html: nieuw };
					lis[b].parentNode.replaceChild( form_errors_regel( p ), lis[b] );
				}
				over.push( p || {} );
			}
			if (!over.length) {
				form_errors_clear( form );
				return null;
			}
			var kopNu = bestaand.getElementsByTagName('p')[0];
			if (kopNu && kopNu.textContent !== form_errors_koptekst( over )) kopNu.textContent = form_errors_koptekst( over );
			return bestaand;
		}
	}

	// Alleen fouten van DIT formulier. arrValidationErrors is per validatieronde leeg
	// gemaakt, maar een veld kan inmiddels hersteld zijn zonder dat de ronde opnieuw
	// liep — daarom telt data-error van het veld, niet wat er ooit in de lijst kwam.
	var regels = [];
	for (var t=0; t<arrValidationErrors.length; t++) {
		var post = arrValidationErrors[t];
		if (post.fld) {
			if (form_field_form( post.fld ) !== form) continue;
			// Alleen meldingen die nu bij het veld horen: na een herstel en een nieuwe fout staat de oude er ook nog in.
			if (!form_field_heeft_fout( post.fld, post.html )) continue;
		}
		regels.push( post );
	}

	if (!regels.length) {
		form_errors_clear( form );
		return null;
	}

	var box = form_errors_find( form );
	if (!box) {
		box = document.createElement('div');
		box.className = form_errors_classname;
		// role=alert laat een schermlezer de melding voorlezen zodra hij verschijnt.
		box.setAttribute('role', 'alert');
		form_errors_plaats( form, box );
		form.formval_vlak = box;
	}
	while (box.firstChild) box.removeChild( box.firstChild );

	var kop = document.createElement('p');
	kop.className = form_errors_classname + '__intro';
	kop.appendChild( document.createTextNode( form_errors_koptekst( regels ) ) );
	box.appendChild( kop );

	var lijst = document.createElement('ul');
	for (var r=0; r<regels.length; r++) {
		lijst.appendChild( form_errors_regel( regels[r] ) );
	}
	box.appendChild( lijst );

	// Bij een lang formulier of een fout in een andere tab staat het vlak buiten beeld.
	// Zonder dit lijkt het of er niets gebeurt.
	if (box.scrollIntoView) {
		try { box.scrollIntoView({block: 'nearest'}); } catch(e) { box.scrollIntoView(); }
	}
	return box;
}

//
//	Eén regel in de samenvatting. De fouttekst is HTML (hij bevat een
//	libval__strong-span met de veldnaam), dus die gaat als innerHTML naar binnen.
//
//	Een knop, geen link: de regel navigeert niet, hij brengt een veld in beeld.
//	Een schermlezer kondigt dit aan als knop (de box heeft role=alert, dus een
//	rij "links" die nergens heen gaan is precies wat je niet wilt horen), en er
//	komt geen '#' in de URL wanneer de handler onverhoopt niet aan bod komt —
//	deze applicatie bewaart state in de URL, dus dat is geen onschuldige ruis.
//	type='button' is verplicht: de samenvatting staat BINNEN het formulier en
//	een knop zonder type verstuurt het.
//
function form_errors_regel( post ) {
	var li = document.createElement('li');
	li.formval_post = post;
	if (!post.fld) {
		li.innerHTML = post.html;
		return li;
	}
	var knop = document.createElement('button');
	knop.type = 'button';
	knop.className = form_errors_classname + '__veld';
	knop.innerHTML = post.html;
	lib_addEvent( knop, 'click', function( e ) {
		if (e && e.preventDefault) e.preventDefault();
		form_field_reveal( post.fld );
		return false;
	});
	li.appendChild( knop );
	return li;
}

//
//	Breng een veld in beeld: activeer de tab waar het in zit en zet de focus erop.
//	Werd alleen door form_valid() gedaan; de regels in de samenvatting hebben het net zo
//	hard nodig, want die verwijzen vaak naar een veld in een tab die niet vooraan staat.
//
function form_field_reveal( fld ) {
	if (!fld) return;
	if (typeof jQuery != 'undefined') {
		var objActiveTabPanel = null;
		var cur_elt = fld.parentElement;
		while (cur_elt) {
			// assumption: jQuery tab has element Role set to tab
			if (cur_elt.getAttribute("role")=="tabpanel")
				objActiveTabPanel = cur_elt;
			cur_elt = cur_elt.parentElement;
		}
		if (objActiveTabPanel && objActiveTabPanel.parentElement) {
			try {
				$('#' + objActiveTabPanel.parentElement.id).tabs('select', objActiveTabPanel.id);
			} catch(e) {}
		}
	}
	// Een veld in een paneel van <cma-tabs> (slot="tab-N"): dat tabblad openen.
	for (var anc = fld.parentElement; anc; anc = anc.parentElement) {
		var slot = anc.getAttribute && anc.getAttribute('slot');
		var m = slot && /^tab-(\d+)$/.exec(slot);
		var tabs = m && anc.parentElement;
		if (tabs && tabs.tagName && tabs.tagName.toUpperCase()=='CMA-TABS' && typeof tabs.selectTab=='function') {
			try { tabs.selectTab(parseInt(m[1], 10)); } catch(e) {}
		}
	}
	try { fld.focus(); } catch(e) {}
	// Een veld dat zelf niet te zien is (een verborgen veld dat een upload bijhoudt, een veld onder een eigen knop): breng
	// zijn label of het dichtstbijzijnde zichtbare blok eromheen in beeld, anders lijkt de klik in het vlak niets te doen.
	if (fld.type=='hidden' || (fld.getClientRects && !fld.getClientRects().length)) {
		var doel = null;
		if (fld.id && fld.ownerDocument) {
			var lbls = fld.ownerDocument.getElementsByTagName('label');
			for (var l=0; l<lbls.length && !doel; l++) {
				if (lbls[l].getAttribute('for')==fld.id && lbls[l].getClientRects().length) doel = lbls[l];
			}
		}
		for (var o = fld.parentElement; o && !doel; o = o.parentElement) {
			if (o.getClientRects && o.getClientRects().length) doel = o;
		}
		if (doel && doel.scrollIntoView) {
			try { doel.scrollIntoView({block: 'center'}); } catch(e) { doel.scrollIntoView(); }
		}
	}
}

//
//	Validate a single form field
//
function form_field_disabled( fld ) {
	if (!fld) return false;
	if (fld.disabled) return true;
	try { return !!(fld.matches && fld.matches(':disabled')); } catch(e) { return false; }
}

function form_valid_field( objfield ) {
	var bfld_error  = false;
	var regs;
	if (form_field_disabled( objfield )) return true;

	if (objfield.name) {
		var strfieldname = objfield.name;
		var sNiceField = objfield.getAttribute("data-label");
		
		// reset error (ook de lijst met meldingen van dit veld, zie form_valid_add_error)
		objfield.setAttribute("data-error", "")
		objfield.setAttribute("data-error-short", "")
		objfield.formval_fouten = [];
		// Een webcomponent meldde ongeldige invoer (form_field_melding) die nog niet hersteld is: die melding blijft staan.
		if (objfield.formval_eigen) {
			form_valid_add_error( objfield, objfield.formval_eigen, objfield.formval_eigen.replace(/<[^>]*>/g, '') );
			bfld_error = true;
		}
		
		// trim value
		if (objfield.type=="text") { 
			objfield.value = objfield.value.trim();
		}
		
		form_set_field_label( objfield );
		
		var reqAttr = (objfield.getAttribute("data-required") || '').toUpperCase();
		if (reqAttr && reqAttr !== 'N' && reqAttr !== 'FALSE' && reqAttr !== '0' && reqAttr !== 'NO') {
			if (objfield.type) {
				switch (objfield.type) {
					case 'checkbox':
					case 'radio':
						if (!form_check_required_radio_checkbox(objfield.form,strfieldname)) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + objfield.getAttribute("data-label") + '</span> is niet ' + (objfield.type=='checkbox' ? 'aangevinkt' : 'geselecteerd'), 'Geen waarde ' + (objfield.type=='checkbox' ? 'aangevinkt' : 'geselecteerd'));
							bfld_error = true;
						} else {
							form_valid_add_error( objfield, '');
						}
						break; 
						
					default:
						// Met een gemelde ongeldige invoer is het veld niet leeg (er staat iets, alleen fout): niet ook "niet ingevuld".
						if (objfield.value=='' && !objfield.formval_eigen) {
							form_valid_add_error( objfield, '<span class="libval__strong">'+sNiceField+'</span> is niet ' + (/^(select-one|select-multiple|lib-combo|lib-radio-group)$/.test(objfield.type)?'geselecteerd':'ingevuld'), 'Een waarde is vereist' );
							bfld_error = true;
						}
						break;
				}
			}
		}
		
		//?? undefined sometimes pops up as a value!?
		if (!bfld_error && objfield.value!='' && objfield.value!='undefined') {
		
			// see if other validation types are indicated
			var sFixedLength = objfield.getAttribute("data-length");
			if (sFixedLength) {
				if (objfield.value.length!=sFixedLength) {
					form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> moet '+sFixedLength+' karakters lang zijn','Dit veld moet '+sFixedLength+' karakters lang zijn');
					bfld_error = true;
				}
			}
	
			var sMaxLength = objfield.getAttribute("data-length-max");
			if (sMaxLength) {
				if (objfield.value.length>sMaxLength) {
					form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> mag niet langer zijn dan '+sMaxLength+' karakters','Dit veld moet maximaal '+sMaxLength+' karakters bevatten');
					bfld_error = true;
				}
			}
	
			var sValidate = objfield.getAttribute("data-validation-type");
			switch ((sValidate+'').toLowerCase()) {
			
				case 'password':
					// Een nieuw wachtwoord (lib-password-strength zet dit type en data-password-min op het veld): de regels van die component.
					// Zonder de component op de pagina geen controle hier; de server controleert altijd zelf (WachtwoordSterkte).
					var Sterkte = window.customElements && window.customElements.get('lib-password-strength');
					var sMin = objfield.getAttribute("data-password-min") || 'medium';
					if (Sterkte && !Sterkte.haalt(objfield.value, sMin)) {
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is te zwak: minimaal ' + Sterkte.label(sMin).toLowerCase(), 'Te zwak: minimaal ' + Sterkte.label(sMin).toLowerCase());
						bfld_error = true;
					}
					break;

				case 'ip-address':
					var re = /[0-9\.\;]$/;
					objfield.value = objfield.value.lib_trim_all();
					if (objfield.value.length>0) {
						if (!re.test( objfield.value)) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> ongeldig ip-adres','Een IP adres mag alleen nummers, punten en ; bevatten');	
							bfld_error = true;
						}
					}
					break; 
					
				case 'number':
					objfield.value = objfield.value.lib_trim_all();
					if (objfield.value.length>0) {
						if (isNaN(objfield.value.replace(",", "."))) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> mag alleen nummers bevatten','Alleen nummers zijn toegestaan');	
							bfld_error = true;
						}
					}
					break;
					
				case 'huisnummer_met_toevoeging':
					var re = /[0-9]{1,7}[a-zA-Z-]{0,5}$/;
					objfield.value = objfield.value.lib_trim_all();
					if (objfield.value.length>0) {
						if (!re.test( objfield.value)) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> moet nummers bevatten','Een huisnummer moet nummers bevatten');	
							bfld_error = true;
						}
					}
					break;	
					
				case 'address':
				case 'adres':
					if (objfield.value.length>0) {
						if (!objfield.value.lib_contains_numbers()) {
							form_valid_add_error( objfield, 'bij <span class="libval__strong">' + sNiceField + '</span> ontbreekt het huisnummer','Het huisnummer ontbreekt');
							bfld_error = true;
						}
						if (objfield.value.length>0 && objfield.value.length<3) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is geen volledig adres','Geen volledig adres');
							bfld_error = true;
						}
					}
					break;
					
				case 'email':
					// Een e-mailadres is altijd in kleine letters, zoals de server het bewaart (alleen zetten als het iets verandert: de cursor)
					var sEmail = objfield.value.lib_trim_all().toLowerCase();
					if (sEmail !== objfield.value) { objfield.value = sEmail; }
					if (objfield.value.length>0) {
						if (!lib_form_valid_email(objfield)) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is geen geldig email adres','Ongeldig email adres');
							bfld_error = true;
						}
					}
					break;
					
				case 'time':
					var re = /^(\d{1,2})$/; 
					if(regs = objfield.value.match(re)) {
						objfield.value=objfield.value+":00";
					}
					var re = /^(\d{1,2}):$/; 
					if(regs = objfield.value.match(re)) {
						objfield.value=objfield.value+"00";
					}
					var re = /^(\d{1,2})(\D{1})1$/; 
					if(regs = objfield.value.match(re)) {
						objfield.value=objfield.value+"5";
					}
					var re = /^(\d{1,2})(\D{1})3$/; 
					if(regs = objfield.value.match(re)) {
						objfield.value=objfield.value+"0";
					}
					var re = /^(\d{1,2})(\D{1})4$/; 
					if(regs = objfield.value.match(re)) {
						objfield.value=objfield.value+"5";
					}
					objfield.value=objfield.value.replace(" ", ":")
					var re = /^(\d{1,2}):(\d{1,2})(:00)?([ap]m)?$/; 
					if(regs = objfield.value.match(re)) { 
						if(regs[4]) { 
							// 12-hour time format with am/pm 
							if(regs[1] < 1 || regs[1] > 12) { 
								form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> bevat een ongeldige uren-indicatie ' + regs[1],'Ongeldige uur-indicatie'); 
								bfld_error = true;
							} 
						} else { 
							// 24-hour time format 
							if(regs[1] > 23) { 
								form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> bevat een ongeldige uren-indicatie ' + regs[1],'Ongeldige uren-indicatie'); 
								bfld_error = true;
							} 
						} 
						if (regs[2] < 0 || regs[2] > 59) { 
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> bevat een ongeldige minuten-indicatie ' + regs[2],'Ongeldige minuten-indicatie'); 
							bfld_error = true;
						} 
						// assure time has right format, adding zero's
						objfield.value = regs[1].toString()+":"+lib_right('0'+regs[2].toString(),2);
						
					} else { 
					
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is een ongeldig tijdformaat (uu:mm)', 'Ongeldige tijd (uu:mm)'); 
						bfld_error = true;
						
					} 
					break;
					
				case 'datum':
					var currentDate = new Date();
					var tmp 		= objfield.value;				
					var dMaximum 	= (objfield.getAttribute("date-maximum") ? $.trim(objfield.getAttribute("date-maximum")) : "");
					var dMinimum 	= (objfield.getAttribute("date-minimum") ? $.trim(objfield.getAttribute("date-minimum")) : ""); 
				
					var re = /^(\d{8})$/;
					// geen streepjes
					// 01012016
					if(regs = objfield.value.match(re)) {	
						objfield.value = tmp.substring(0,2) + "-" + tmp.substring(2).substring(0,2) + "-" + tmp.substring(2).substring(2)
					}	

					var re = /^(\d{1,2})$/;
					// geen maand/jaar
					// 
					if(regs = objfield.value.match(re)) {
//						console.log (objfield.value.substring(0,2) + "-" + lib_right('0'+currentDate.getMonth().toString()) + "-" + currentDate.getFullYear().toString() );
						objfield.value = objfield.value + "-" + lib_right('0'+(currentDate.getMonth()+1).toString(),2) + "-" + currentDate.getFullYear().toString();
					}
					
					// geen streepjes en geen jaar 
					// 0101
					var re = /^(\d{4})$/;
					if(regs = objfield.value.match(re)) {	
						objfield.value = tmp.substring(0,2) + "-" + tmp.substring(2) + "-" + currentDate.getFullYear().toString()
					}
		

					// regular expression to match required date format (2do: specify the date range in data- fields)
					// hardcoded in dutch format, for english i suggest making a new type: date!
					// 2do: skip entire year!
					var re = /^(\d{1,2})-(\d{1,2})$/; 
					// geen jaar ingevuld, even toevoegen
					if(regs = objfield.value.match(re)) { 
						objfield.value = lib_right('0'+regs[1].toString(),2)+"-"+lib_right('0'+regs[2].toString(),2)+"-"+currentDate.getFullYear().toString()
					}
					
							
					// Een kort ingetikt jaartal eerst uitschrijven, want dat is invoergemak
					// en geen datumvraag: "01-04-26" hoort 2026 te worden voordat er iets
					// over de geldigheid gezegd wordt.
					var re = /^(\d{1,2})-(\d{1,2})-(\d{1,4})$/;
					if(regs = objfield.value.match(re)) {
						var nJaar = parseInt(regs[3],10);
						if (regs[3].length < 4) {
							if (nJaar <= 40) { nJaar += 2000 }
							else if (nJaar < 100) { nJaar += 1900 }
							else { nJaar += 1000 }
							objfield.value = regs[1] + "-" + regs[2] + "-" + nJaar.toString();
						}
					}

					// Vanaf hier beslist lib_datum_ontleed() wat een datum is — dezelfde
					// regels als Date::normalize() op de server, zodat het formulier niets
					// doorlaat wat daar alsnog NULL wordt. Het herkent ook de jjjj-mm-dd
					// die <lib-datepicker> aflevert; die viel hier vroeger buiten het
					// patroon en gold dus altijd als "ongeldig datumformaat".
					var bIsoInvoer = /^\d{4}-/.test(lib_trim(objfield.value));
					var oDatum = lib_datum_ontleed(objfield.value);
					if (!oDatum.geldig) {
						var sReden = {
							'dag':          'bevat een ongeldige dag',
							'maand':        'bevat een ongeldige maand',
							'jaar':         'bevat een ongeldig jaar (1900 t/m 2099)',
							'bestaat niet': 'bevat een datum die niet bestaat'
						}[oDatum.reden] || 'is een ongeldig datumformaat (dd-mm-jjjj)';
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> ' + sReden, 'Ongeldige datum');
						bfld_error = true;
					} else {
						// Vergelijken op jjjj-mm-dd: dat sorteert als tekst en date-minimum
						// / date-maximum staan al in die volgorde.
						if (dMinimum != "" && lib_datum_normaliseer(dMinimum) > oDatum.iso) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> bevat een datum in het verleden', 'Datum in verleden');
							bfld_error = true;
						}
						if (bfld_error == false && dMaximum != "" && lib_datum_normaliseer(dMaximum) < oDatum.iso) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> bevat een datum te ver in de toekomst', 'Datum te ver in toekomst');
							bfld_error = true;
						}
						// Netjes uitgeschreven terug, in de notatie waarin het veld hem
						// aanleverde: een datumkiezer verwacht zijn eigen jjjj-mm-dd terug.
						objfield.value = bIsoInvoer ? oDatum.iso : lib_datum_nl(oDatum.iso);
					}
					break;
					
				case 'telefoon':
					var re = /(^\+[0-9]{2}|^\+[0-9]{2}\(0\)|^\(\+[0-9]{2}\)\(0\)|^00[0-9]{2}|^0)([0-9]{9}$|[0-9\-\s]{10}$)/;
					// strip spaces, outer and inner
					objfield.value = objfield.value.lib_trim_all();
					if (!re.test( objfield.value)) {
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is een ongeldig telefoonnummer (10 cijfers)', 'Ongeldig telefoonummer'); 
						bfld_error = true;
					};
					break;
					
				case 'telephone':
					var re = /[0-9\-\+\)\(\s]{10,15}?/;
					// strip spaces, outer and inner
					objfield.value = objfield.value.lib_trim_all();
					if (!re.test( objfield.value)) {
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is een ongeldig telefoonnummer', 'Ongeldig telefoonummer'); 
						bfld_error = true;
					};
					break;
					
				case 'postcode':
					var re = /[0-9]{4}\s*[a-zA-Z]{2}$/;
					objfield.value = objfield.value.lib_trim_all();
					if (!re.test( objfield.value)) {
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is een ongeldige postcode', 'Ongeldige postcode'); 
						bfld_error = true;
					} else {
						objfield.value = objfield.value.toUpperCase();
					}
					break;
					
				case 'postalcode':
					var re = /[0-9|a-z|A-Z]{4,8}?/;
					// strip spaces, outer and inner
					objfield.value = objfield.value.lib_trim_all();
					if (!re.test( objfield.value)) {
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is een ongeldige postcode', 'Ongeldige postcode'); 
						bfld_error = true;
					};
					break;
					
				case 'url':
					if (objfield.value.length>0) {
						if (objfield.value.substring(0,6).toLowerCase()!="tel://" && objfield.value.substring(0,9).toLowerCase()!="mailto://" && objfield.value.substring(0,7).toLowerCase()!="http://" && objfield.value.substring(0,8).toLowerCase()!="https://" ) {
							objfield.value = "https://" + objfield.value 
						}
						objfield.value = objfield.value.replace(" ","%20");
						var re = /(http|ftp|https):\/\/[\w\-_]+(\.[\w\-_]+)+([\w\-\.,@?^=%&amp;:\/~\+#]*[\w\-\@?^=%&amp;\/~\+#])?/;
                        if (!re.test(objfield.value.toLowerCase())) {
							form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is een ongeldig internet adres', 'Ongeldig internet adres'); 
							bfld_error = true;
						}
					}
					break;
					
				// Customer specific codes
				case 'rino_opleidingscode':
					objfield.value = objfield.value.replace(" ","");
					objfield.value = objfield.value.toUpperCase();
					var re = /[A-Z]{1,5}[0-9]{1,4}[A-Z]{0,1}?/;
					if (!re.test( objfield.value)) {
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is geen geldige opleidingscode', 'Ongeldige opleidingscode'); 
						bfld_error = true;
					}
					break;					
					
				// Customer specific codes
				case 'rino_big_opleidingscode':
					objfield.value = objfield.value.replace(" ","");
					objfield.value = objfield.value.toUpperCase();
					var re = /(KP|GZ|PT|PJ|NP|KNP|OG)[1-9]{2,4}[A-Z]{0,1}?/;
					if (!re.test( objfield.value)) {
						form_valid_add_error( objfield, '<span class="libval__strong">' + sNiceField + '</span> is geen geldige BIG-opleidingscode', 'Ongeldige BIG-opleidingscode'); 
						bfld_error = true;
					}
					break;	
			}
		}
	}
	return !bfld_error;
}

//
//	Enkele velds validatie
//
function form_valid_add_error( fld, cLongError, cShortError) {
	if (!cShortError) {
		cShortError = cLongError.replace("<span class='libval__strong'>","").replace("</span>","")
	}
	if (cLongError!="") {
		if (strValidationError.indexOf( cLongError )==-1) {
			strValidationError+=(' - ' + cLongError + '<br/>');
			// Zelfde ontdubbeling als hierboven: dezelfde melding staat er één keer in,
			// ook als meerdere radio's van dezelfde groep hem opleveren.
			arrValidationErrors.push({ fld: fld || null, html: cLongError });
		}
	}
	if (fld) {
		// Een veld kan meer dan één melding hebben (verplicht én een eigen controle in data-validation, of twee meldingen van
		// de server): die staan allemaal in fld.formval_fouten en allemaal in het vlak. Leeg (cLongError '') = het veld is goed.
		if (cLongError) {
			if (!fld.formval_fouten) fld.formval_fouten = [];
			if (fld.formval_fouten.indexOf( cLongError )==-1) fld.formval_fouten.push( cLongError );
		} else {
			form_field_groep( fld ).forEach(function( g ) {
				g.formval_fouten = [];
				if (g !== fld && g.getAttribute && g.getAttribute("data-error")) {
					g.setAttribute("data-error", ""); g.setAttribute("data-error-short", ""); g.removeAttribute("aria-invalid");
				}
			});
		}
		fld.setAttribute( "data-error", cLongError);
		fld.setAttribute( "data-error-short", cShortError);
		// aria-invalid maakt de foutstatus ook zonder kleur kenbaar.
		if (fld.setAttribute) {
			if (cLongError) { fld.setAttribute("aria-invalid", "true"); }
			else { fld.removeAttribute("aria-invalid"); }
		}
		form_field_show_error( fld );
	}
}

//
//	De rondjes of vinkjes van dezelfde groep (zelfde naam in hetzelfde formulier), of alleen het veld zelf. De melding van een
//	groep hangt aan één rondje; kiest iemand een ander rondje, dan is de hele groep goed.
//
function form_field_groep( fld ) {
	var form = form_field_form( fld );
	if (!form || !fld.name || (fld.type!='radio' && fld.type!='checkbox')) return [fld];
	var uit = [];
	for (var i=0; i<form.elements.length; i++) {
		var e = form.elements[i];
		if (e.name==fld.name && e.type==fld.type) uit.push(e);
	}
	return uit.length ? uit : [fld];
}

//	Staat deze melding nog bij het veld (of is het veld inmiddels hersteld)?
function form_field_heeft_fout( fld, html ) {
	return !!(fld && fld.formval_fouten && fld.formval_fouten.indexOf( html ) > -1);
}

//
//	Eén veld meldt zelf een fout, buiten form_valid om: een webcomponent na ongeldige invoer ("Ongeldige dag 32",
//	"'25:00' is geen geldige tijd"). De melding komt als regel in het vlak van het formulier, naast de meldingen die er al
//	staan; geen browserballon. Met een lege melding is het veld weer goed: zijn regel verdwijnt. Geeft false als
//	het veld niet in een formulier staat (dan meldt de aanroeper het zelf). Zolang de melding staat, houdt form_valid() het
//	formulier tegen (zie form_valid_field): anders ging de oude waarde mee en was de ingetikte stilletjes weg.
//
//	    form_field_melding(kiezer, 'Ongeldige dag 32');   form_field_melding(kiezer, '');
//
function form_field_melding( fld, melding ) {
	var form = form_field_form( fld );
	if (!form) return false;
	if (!(form.getAttribute("data-form-init"))) form_init( form );
	form_set_field_label( fld );
	if (fld.formval_eigen && fld.formval_fouten) {
		var oud = fld.formval_fouten.indexOf( fld.formval_eigen );
		if (oud > -1) fld.formval_fouten.splice( oud, 1 );
	}
	fld.formval_eigen = null;
	if (melding) {
		var esc = function(t) { return String(t).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); };
		var lbl = fld.getAttribute('data-label') || '';
		// Na de naam gaat de zin met een kleine letter verder: "Begindatum: ongeldige dag 32".
		var html = lbl ? '<span class="libval__strong">' + esc(lbl) + '</span>: ' + esc(melding.charAt(0).toLowerCase() + melding.slice(1)) : esc(melding);
		form_valid_add_error( fld, html, melding );
		fld.formval_eigen = html;
		form_errors_render( form );
	} else {
		if (!(fld.formval_fouten && fld.formval_fouten.length)) form_valid_add_error( fld, '', '' );
		form_errors_render( form, true );
	}
	return true;
}


//
//	Overridable function to show a field error
//
//	Markeert het veld (klasse invalid, zie library.css). Er wordt GEEN tooltip meer naast
//	het veld gezet: die werd absoluut gepositioneerd met lib_getAbsoluteOffsetLeft/Top, en
//	dat gaat mis zodra het veld in een tab, een scrollende container of een element met
//	offsetWidth 0 zit — dan stond het vlaggetje ergens anders dan bij het veld. Het
//	overzicht staat nu in div.form_errors bovenaan het formulier, waar het niet kan
//	verschuiven en waar in één oogopslag álles staat wat nog moet.
//
function form_field_show_error( fld ) {
	if (!fld) return;
	var cShortError = fld.getAttribute( "data-error-short");
	form_field_set_valid_classname (fld, !(cShortError));
}

//
//	Default handler for field focus
//
//	Toonde het vlaggetje opnieuw zodra je in een fout veld klikte. Zonder deze handler zou
//	het vlaggetje via de achterdeur terugkomen; het veld blijft gemarkeerd en de melding
//	staat in de samenvatting bovenaan.
//
function form_field_focus( e ) {
}

//
//	Default handler for field focus loss
//
//	Herstelt de gebruiker het veld, dan verdwijnt zijn regel uit het vlak (form_errors_render met bijwerken). Een nieuwe fout
//	bij een veld zonder regel maakt het veld rood maar komt pas bij het versturen in de lijst; had het veld al een regel, dan
//	toont die de nieuwe melding. Alleen als het vlak er al staat: tijdens het invullen van een leeg
//	formulier hoort er nog niets te verschijnen.
//
function form_field_blur( e ) {
	var fld = e.target ? e.target : e.srcElement;
	if (form_valid_field( fld ) ) {
		form_field_set_valid_classname ( fld, true);
		if (fld.removeAttribute) { fld.removeAttribute("aria-invalid"); }
	}
	var form = form_field_form( fld );
	// Na de andere controles van dit moment: een scherm met een eigen vormcontrole (focusout komt na blur) kan het veld alsnog afkeuren.
	if (form && form_errors_active( form )) setTimeout( function() { form_errors_render( form, true ); }, 0 );
}


//
//	Default handler for field click (initialised for checkboxes and radiobuttons)
//
function form_field_click( evt ) {
	var elt = document.activeElement ? document.activeElement : evt.currentTarget;
	// clear error
	elt.setAttribute( "data-error-short", "");
	// re-evaluate
	form_valid_field( elt );
	var form = form_field_form( elt );
	if (form && form_errors_active( form )) {
		form_errors_render( form, true );
	}
}

//
//	Kiezen telt meteen, ook zonder het veld te verlaten: een rondje (aangeklikt via zijn label, het rondje zelf is vaak verborgen),
//	een keuzelijst of een webcomponent (lib-datepicker, lib-combo ...) houdt geen focus die het kan verliezen. Eén luisteraar voor
//	alle formulieren, en alleen als er al een vlak met meldingen staat.
//
function form_field_change( e ) {
	var fld = e.target;
	if (fld && fld.closest && !fld.name) fld = fld.closest('[name]') || fld;   // een invoerveld binnen een webcomponent
	var form = form_field_form( fld );
	if (form && fld.name && form_errors_active( form )) form_field_blur( { target: fld } );
}
if (document.addEventListener) document.addEventListener('change', form_field_change);

function form_init_all(){
	for (var tel=0;tel<document.forms.length;tel++) {
		form_init( document.forms[tel] );
	}
}

//
//	Initialize a single dynamically created field
//	Call this for fields added to the DOM after form_init has run
//
function form_init_field(objfield) {
	if (!objfield || !objfield.name) return;

	// Skip if already initialized
	if (objfield._formvalInit) return;
	objfield._formvalInit = true;

	// Set up field label
	form_set_field_label(objfield);

	if (objfield.hasAttribute && objfield.hasAttribute("required")) objfield.setAttribute("data-required","J");
	if (objfield.type=='email' && !objfield.getAttribute("data-validation-type")) objfield.setAttribute("data-validation-type","email");
	if (objfield.getAttribute("data-validation-type")=='tijd') objfield.setAttribute("data-validation-type","time");

	// Set up validation-type specific handlers
	var validationType = objfield.getAttribute("data-validation-type");
	if (validationType) {
		switch (validationType.toLowerCase()) {
			case 'number':
				if (typeof isIE !== 'undefined' && isIE && !isIE10) {
					lib_addEvent(objfield, "keydown", lib_form_digitsonly);
				} else {
					objfield.setAttribute("onkeydown", "return lib_form_digitsonly(event);");
				}
				break;
			case 'time':
				if (typeof isIE !== 'undefined' && isIE && !isIE10) {
					lib_addEvent(objfield, "keydown", lib_form_timekey);
				} else {
					objfield.setAttribute("onkeydown", "return lib_form_timekey(event);");
				}
				objfield.setAttribute("maxlength", "5");
				break;
			case 'datum':
				objfield.setAttribute("maxlength", "10");
				break;
		}
	}

	// Set up checkmark disabling for short fields and passwords
	if ((objfield.getAttribute("maxlength") && parseInt(objfield.getAttribute("maxlength")) < 3) || (objfield.type == "password")) {
		objfield.setAttribute("data-disable-checkmark", "yes");
	}

	// Attach blur and focus handlers
	lib_addEvent(objfield, "blur", form_field_blur);
	lib_addEvent(objfield, "focus", form_field_focus);

	// Checkbox/radio specific
	if (objfield.type == 'checkbox' || objfield.type == 'radio') {
		objfield.setAttribute("data-disable-checkmark", "yes");
		lib_addEvent(objfield, "click", form_field_click);
	}
}

//
//	Initialize all fields within a container (for dynamically added content)
//	Call this for containers added to the DOM after form_init has run
//
function form_init_container(container) {
	if (!container) return;

	var inputs = container.querySelectorAll('input, textarea, select');
	for (var i = 0; i < inputs.length; i++) {
		form_init_field(inputs[i]);
	}
}

//
//	Initialises form
//
function form_init( form ) {
	var objfield;
	var strfieldname;
	var blnRequired;
	var flds_arr;
	
	if (!form) return;

	//
	//	Bewaar de required indicatie in data-required (oude notaties: hidden veld required en de required- prefix in de naam omzetten)
	//
	var req_fld = null;
	try {
		req_fld = form["required"];
	}
	catch(e){}
	if (req_fld) flds_arr=lib_array_split( req_fld.value );
	var blnHtmlRequired = false;
	
	for (var tel=0;tel<form.length;tel++) {
		blnRequired = false
		objfield = form.elements[tel];
		if (objfield.name) {
			strfieldname = objfield.name;
			
			form_set_field_label( objfield );
			
			// niet het veld required zelf meenemen
			if (strfieldname.substring(0,8).toLowerCase()=='required' && (strfieldname.toLowerCase()!='required') ) {
				blnRequired = true;
			} else {
				if (flds_arr) blnRequired = ( lib_array_find(flds_arr, strfieldname) != -1 )
			} 

			// Het HTML-attribuut required telt ook als verplicht. De browser toont dan niet zijn eigen ballonnetje (zie onder):
			// de melding komt in de opsomming bovenaan, net als bij data-required.
			if (!blnRequired && objfield.hasAttribute && objfield.hasAttribute("required")) {
				blnRequired = true;
				blnHtmlRequired = true;
			}
			// niet het required veld zelf op required zetten!
			if (blnRequired) {
				objfield.setAttribute("data-required","J");
			}
			if (objfield.type=='email' && !objfield.getAttribute("data-validation-type")) {
				objfield.setAttribute("data-validation-type","email");
			}
			// De Nederlandse naam die schermen gebruiken voor een tijd: dezelfde controle als time.
			if (objfield.getAttribute("data-validation-type")=='tijd') {
				objfield.setAttribute("data-validation-type","time");
			}
			if (objfield.getAttribute("data-validation-type")=='number') {
				
				if (typeof isIE !== 'undefined' && isIE && !isIE10) {
					lib_addEvent(objfield, "keydown", lib_form_digitsonly);
				} else {
					objfield.setAttribute("onkeydown", "return lib_form_digitsonly(event);")
				} 
			}
			if (objfield.getAttribute("data-validation-type")=='time') {
				if (typeof isIE !== 'undefined' && isIE && !isIE10) {
					lib_addEvent(objfield, "keydown", lib_form_timekey);
				} else {
					objfield.setAttribute("onkeydown", "return lib_form_timekey(event);")
				} 
				objfield.setAttribute("maxlength", "5")
			}
			if (objfield.getAttribute("data-validation-type")=='datum') {
				objfield.setAttribute("maxlength", "10")				
			}
			
			if ((objfield.getAttribute("maxlength") && parseInt(objfield.getAttribute("maxlength"))<3) || (objfield.type=="password")){
				objfield.setAttribute("data-disable-checkmark","yes");
			}		
			lib_addEvent(objfield, "blur" , form_field_blur);
			lib_addEvent(objfield, "focus", form_field_focus);
			
			if (objfield.type=='checkbox' || objfield.type=='radio') {
				objfield.setAttribute("data-disable-checkmark","yes");
				lib_addEvent(objfield, "click", form_field_click);			
			}
		}
	}

	if (form.getAttribute("data-ios-clear")) {
		var aFlds = form.getElementsByTagName("textarea");
		for (var i = 0; i < aFlds.length; i++) { 
			aFlds[i].style.paddingRight = "20px";
			aFlds[i].supports_clear = true;
			lib_addEvent(aFlds[i], "focus", form_control_focus);
		}
		// 
		var aFlds = form.getElementsByTagName("input");
		for (var i = 0; i < aFlds.length; i++) { 
			// IE: empty defaults to edit field
			aFlds[i].supports_clear = false;
			if (aFlds[i].type=="text" || aFlds[i].type=="") {
				// 2do: skip fields in the hidden required field list
				if ( !( aFlds[i].readOnly || aFlds[i].getAttribute("data-required") || aFlds[i].maxLength<=10 || aFlds[i].name.substring(0,8).toLowerCase()=='required')) {
					aFlds[i].style.paddingRight = "20px";
					aFlds[i].supports_clear = true;
				}
				// 2do call lib_form_digitsonly for numeric fields (dates?)
			}
			lib_addEvent(aFlds[i], "focus", form_control_focus);
		}
		var aFlds = form.getElementsByTagName("select");
		for (var i = 0; i < aFlds.length; i++) { 
			aFlds[i].supports_clear = false;
			lib_addEvent(aFlds[i], "focus", form_control_focus);
		}
	}
	// Een formulier met HTML-required velden valideerde de browser zelf, met een ballonnetje bij één veld tegelijk. Dat neemt
	// form_valid() over: novalidate zet de browsercontrole uit, en bij versturen loopt form_valid() met de opsomming bovenaan.
	// Alleen voor deze formulieren: een formulier zonder required valideert zoals het altijd deed (zijn eigen onsubmit).
	if (blnHtmlRequired && !form.formval_submit) {
		form.formval_submit = true;
		form.noValidate = true;
		lib_addEvent(form, "submit", function( e ) {
			// Een knop met formnovalidate verstuurt zonder controle, zoals de browser dat ook doet (bv. "Annuleren" of een
			// knop die het verplichte veld niet nodig heeft). novalidate op het formulier zet dat attribuut zelf buiten werking.
			if (e.submitter && e.submitter.formNoValidate) {
				form_errors_show( form, {} );
				return;
			}
			if (!form_valid( form )) {
				if (e.preventDefault) e.preventDefault();
				e.returnValue = false;
				return false;
			}
		});
	}
	form.setAttribute("data-form-init","J");
}

//
//	De zichtbare naam van een veld uit de pagina zelf: bij een keuzegroep (radio/checkbox) de kop van de groep
//	(aria-labelledby van de role=radiogroup/group eromheen, of de legend van de fieldset), anders <label for=id>,
//	aria-labelledby of aria-label van het veld. Zonder verplicht-sterretje en dubbele punt. '' als er niets is.
//
function form_field_label_text( fld ) {
	var doc = fld.ownerDocument || document;
	function tekstVan( ids ) {
		var delen = [];
		var lijst = (ids || '').split(/\s+/);
		for (var i=0; i<lijst.length; i++) {
			var el = lijst[i] ? doc.getElementById(lijst[i]) : null;
			if (el) delen.push(el.textContent);
		}
		return delen.join(' ');
	}
	var tekst = '';
	if (fld.type=='radio' || fld.type=='checkbox') {
		for (var p = fld.parentNode; p && p.getAttribute && !tekst; p = p.parentNode) {
			var rol = p.getAttribute('role');
			if ((rol=='radiogroup' || rol=='group') && p.getAttribute('aria-labelledby')) tekst = tekstVan( p.getAttribute('aria-labelledby') );
			else if (p.tagName && p.tagName.toUpperCase()=='FIELDSET') {
				var lg = p.getElementsByTagName('legend')[0];
				if (lg) tekst = lg.textContent;
			}
			if (p.tagName && p.tagName.toUpperCase()=='FORM') break;
		}
	}
	if (!tekst && fld.getAttribute('aria-labelledby')) tekst = tekstVan( fld.getAttribute('aria-labelledby') );
	if (!tekst && fld.id && fld.type!='radio' && fld.type!='checkbox') {
		var lbls = doc.getElementsByTagName('label');
		for (var l=0; l<lbls.length && !tekst; l++) {
			if (lbls[l].getAttribute('for')==fld.id) tekst = lbls[l].textContent;
		}
	}
	// Een label om het veld heen (<label>Naam <input></label>): zijn tekst zonder die van het veld zelf (de opties van een select).
	if (!tekst && fld.type!='radio' && fld.type!='checkbox') {
		for (var o = fld.parentNode; o && o.tagName && !tekst; o = o.parentNode) {
			if (o.tagName.toUpperCase()=='FORM') break;
			if (o.tagName.toUpperCase()=='LABEL') {
				var kopie = o.cloneNode(true);
				var weg = kopie.querySelectorAll ? kopie.querySelectorAll('input, select, textarea, button') : [];
				for (var w=0; w<weg.length; w++) weg[w].parentNode.removeChild(weg[w]);
				tekst = kopie.textContent;
			}
		}
	}
	if (!tekst && fld.getAttribute('aria-label')) tekst = fld.getAttribute('aria-label');
	return (tekst || '').replace(/\s+/g, ' ').replace(/[\s*:]+$/, '').replace(/^\s+/, '');
}

function form_set_field_label ( objField ) {
	if (!(objField.getAttribute("data-label"))) {
		var theForm = objField.form;
		if (!theForm) return;
		var strfieldname = objField.name;
		if (!strfieldname) return;
		var sNiceField = '';
		var lbl_elt = theForm[strfieldname+'__label'];
		if (lbl_elt) {
			if (lbl_elt.value) {
				sNiceField = lbl_elt.value;
			}
		} 
		if (sNiceField=='') {
			sNiceField = form_field_label_text( objField );
		}
		if (sNiceField=='') {
			// revert to fieldname
			sNiceField = strfieldname;
			if (strfieldname.substring(0,8).toLowerCase()=='required') {
				sNiceField = sNiceField.substring(8);
			}
			sNiceField=sNiceField.replace(/_/gi, " ");
			sNiceField=sNiceField.replace(/-/gi, "");
		}
		sNiceField = sNiceField.substring(0,1).toUpperCase() + sNiceField.substring(1);
		objField.setAttribute("data-label",sNiceField);
	}
}

function form_field_set_valid_classname ( fld, bValid) {

	if (fld.type!="button" && fld.type!="submit") {
		if (!fld.getAttribute("data-disable-checkmark")) {
			// eventuele oude weg
			if (fld.type=="checkbox" || fld.type=='radio') {
				fld = form_find_suitable_parent(fld) || fld;
			}
			fld.className = fld.className.replace( "invalid", "");
			fld.className = fld.className.replace( "valid", "");
			fld.className = fld.className.replace( "  ", " ");
			fld.className = (fld.className ? fld.className + ' ':'') + (bValid ? 'valid' : 'invalid');
		}
	}
}

var lib_clear_elt_name = "lib_clear_editbutton"
//
// 2do: scrolling breaks link between control and clear button
//
function form_create_clearcontrol( elt ) {
	var library_clear_control_elt = $(lib_clear_elt_name);
	if (!library_clear_control_elt) {
		library_clear_control_elt = document.getElementsByTagName("body")[0].appendChild(document.createElement("a"));
	}
	library_clear_control_elt.className = "lib_clear_editbutton";
	library_clear_control_elt.id = lib_clear_elt_name;
	library_clear_control_elt.style.top = (lib_getAbsoluteOffsetTop(elt) + 2).toString() + "px";
	library_clear_control_elt.style.left = (lib_getAbsoluteOffsetLeft(elt) + elt.offsetWidth - library_clear_control_elt.offsetWidth - 3).toString() + "px";
	library_clear_control_elt.title = "Maak veld leeg";
	library_clear_control_elt.edit_field = elt;
	lib_addEvent(library_clear_control_elt, "click", form_clear_fieldvalue);
}

// for now, creates the clear control, but named it general for future enhancements (popup help for instance)
// 
function form_control_focus( evt ) {
	var elt = document.activeElement ? document.activeElement : evt.currentTarget;
	if (elt.supports_clear) {
		form_create_clearcontrol( elt );
	} else {
		form_hide_clearcontrol( );
	}
}

function form_hide_clearcontrol( ) {
	var library_clear_control_elt = $(lib_clear_elt_name);
	if (library_clear_control_elt) {
		library_clear_control_elt.style.top="-30px";
	}
}

function form_clear_fieldvalue( elt ) {
	var library_clear_control_elt = $(lib_clear_elt_name);
	var edt = library_clear_control_elt.edit_field;
	if (edt) {	
		edt.value="";
		edt.focus();
	}	
}

function form_check_required_radio_checkbox( frm, rad_name ) {
	var bRet=false;

	for (var t=0;t<frm.length;t++) {
		if (frm[t].name) {
		    if (frm[t].name.toLowerCase()==rad_name.toLowerCase()) {
			    if (frm[t].checked) bRet=true;
			}
		}
	}
	return bRet; 
}

//	Zoekt het formulier bij een invoerveld
//
function form_find_form( elt ) {
	var cur_elt = elt;
	var the_form = null;
	while (cur_elt.parentNode && !the_form ) {
		if (cur_elt.tagName.toLowerCase()=="form") the_form = cur_elt;
		cur_elt = cur_elt.parentNode;
	}
	return the_form;
}

//	Zoekt een parent van een checkbox/radiobutton waarin de layout kan vallen
//
function form_find_suitable_parent( elt ) {
	var the_elt = null;
	var cur_elt = elt;
	while (cur_elt.parentNode && !the_elt ) {
		if (cur_elt.tagName.toLowerCase()=="td" || cur_elt.tagName.toLowerCase()=="div" || cur_elt.tagName.toLowerCase()=="span") the_elt = cur_elt;
		cur_elt = cur_elt.parentNode;
	}
	return the_elt;
}