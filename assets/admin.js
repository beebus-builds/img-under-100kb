/**
 * Under 100KB admin UI.
 */
( function () {
	'use strict';

	var app = document.getElementById( 'iub-app' );
	if ( ! app || typeof iubAdmin === 'undefined' ) {
		return;
	}

	var scanBtn     = document.getElementById( 'iub-scan' );
	var compressBtn = document.getElementById( 'iub-compress' );
	var checkAll    = document.getElementById( 'iub-check-all' );
	var table       = document.getElementById( 'iub-table' );
	var tbody       = table.querySelector( 'tbody' );
	var emptyMsg    = document.getElementById( 'iub-empty' );
	var summary     = document.getElementById( 'iub-summary' );
	var progress    = document.querySelector( '.iub-progress' );
	var progressBar = progress.querySelector( '.iub-progress-bar' );

	var SCAN_LABEL  = scanBtn.textContent;
	var items       = [];

	/* ------------------------------------------------------------------ */

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', iubAdmin.nonce );
		for ( var key in data ) {
			if ( Object.prototype.hasOwnProperty.call( data, key ) ) {
				body.append( key, data[ key ] );
			}
		}
		return fetch( iubAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( res ) {
			return res.json();
		} );
	}

	function fmt( bytes ) {
		bytes = Number( bytes ) || 0;
		if ( bytes < 1024 ) {
			return bytes + ' B';
		}
		if ( bytes < 1048576 ) {
			return ( bytes / 1024 ).toFixed( 1 ) + ' KB';
		}
		return ( bytes / 1048576 ).toFixed( 2 ) + ' MB';
	}

	function esc( str ) {
		var div = document.createElement( 'div' );
		div.textContent = str == null ? '' : String( str );
		return div.innerHTML;
	}

	function msgOf( res, fallback ) {
		return ( res && res.data && res.data.message ) || fallback;
	}

	function setStatus( item, cls, text ) {
		if ( ! item.el ) {
			return;
		}
		var cell = item.el.querySelector( '.iub-status-cell' );
		if ( ! cell ) {
			return;
		}
		cell.innerHTML = '';
		var span = document.createElement( 'span' );
		span.className = cls;
		span.textContent = text;
		cell.appendChild( span );
	}

	function updateCompressBtn() {
		var anyChecked = items.some( function ( item ) {
			return item.checked;
		} );
		compressBtn.disabled = ! anyChecked;
	}

	/* ------------------------------------------------------------------ */

	function render() {
		tbody.innerHTML = '';

		items.forEach( function ( item ) {
			var tr = document.createElement( 'tr' );

			var checkTd = document.createElement( 'th' );
			checkTd.className = 'check-column';
			var checkbox = document.createElement( 'input' );
			checkbox.type = 'checkbox';
			checkbox.className = 'iub-check';
			checkbox.checked = !! item.checked;
			checkTd.appendChild( checkbox );

			tr.appendChild( checkTd );
			tr.innerHTML +=
				'<td class="iub-col-thumb"><img src="' + esc( item.thumb ) + '" alt="" loading="lazy" width="40" height="40"></td>' +
				'<td class="iub-title" title="' + esc( item.title ) + '">' + esc( item.title ) + '</td>' +
				'<td>' + item.width + '×' + item.height + '</td>' +
				'<td>' + esc( item.mime ) + '</td>' +
				'<td class="iub-size">' + fmt( item.size ) + '</td>' +
				'<td class="iub-status-cell"></td>';

			tbody.appendChild( tr );

			item.el = tr;
			item.checkbox = checkbox;

			if ( item.has_backup ) {
				var restore = document.createElement( 'button' );
				restore.type = 'button';
				restore.className = 'button-link iub-restore';
				restore.textContent = 'Restore';
				restore.setAttribute( 'data-id', item.id );
				tr.querySelector( '.iub-status-cell' ).appendChild( restore );
			}
		} );

		table.hidden = items.length === 0;
		emptyMsg.hidden = items.length !== 0;
	}

	function updateSummary( data ) {
		summary.textContent = items.length
			? 'Found ' + items.length + ' image(s) over ' + fmt( data.limit ) + ' — ' + fmt( data.excess ) + ' above the limit.'
			: 'No images over ' + fmt( data.limit ) + '. Nice.';
	}

	/* ------------------------------------------------------------------ */

	scanBtn.addEventListener( 'click', function () {
		scanBtn.disabled = true;
		scanBtn.textContent = iubAdmin.i18n.scanning;
		summary.textContent = '';

		post( 'iub_scan' ).then( function ( res ) {
			scanBtn.disabled = false;
			scanBtn.textContent = SCAN_LABEL;

			if ( ! res || ! res.success ) {
				summary.textContent = msgOf( res, 'Scan failed.' );
				return;
			}

			items = res.data.items.map( function ( item ) {
				item.checked = true;
				return item;
			} );

			render();
			updateSummary( res.data );
			compressBtn.disabled = items.length === 0;
			checkAll.checked = items.length > 0;
		} ).catch( function () {
			scanBtn.disabled = false;
			scanBtn.textContent = SCAN_LABEL;
			summary.textContent = 'Scan failed (network error).';
		} );
	} );

	checkAll.addEventListener( 'change', function () {
		items.forEach( function ( item ) {
			item.checked = checkAll.checked;
			if ( item.checkbox ) {
				item.checkbox.checked = checkAll.checked;
			}
		} );
		updateCompressBtn();
	} );

	tbody.addEventListener( 'change', function ( e ) {
		if ( ! e.target.classList.contains( 'iub-check' ) ) {
			return;
		}
		var id = e.target.closest( 'tr' ).rowIndex;
		if ( items[ id ] ) {
			items[ id ].checked = e.target.checked;
		}
		updateCompressBtn();
	} );

	tbody.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.iub-restore' );
		if ( ! btn ) {
			return;
		}

		var id = btn.getAttribute( 'data-id' );
		btn.disabled = true;

		post( 'iub_restore', { id: id } ).then( function ( res ) {
			var item = items.find( function ( i ) {
				return String( i.id ) === String( id );
			} );

			if ( res && res.success && item ) {
				item.has_backup = false;
				item.size = res.data.size || item.size;
				if ( item.el ) {
					var sizeCell = item.el.querySelector( '.iub-size' );
					if ( sizeCell ) {
						sizeCell.textContent = fmt( item.size );
					}
					btn.remove();
				}
				summary.textContent = 'Original restored for #' + id + '.';
			} else {
				btn.disabled = false;
				setStatus( item, 'err', msgOf( res, 'Restore failed.' ) );
			}
		} ).catch( function () {
			btn.disabled = false;
		} );
	} );

	compressBtn.addEventListener( 'click', function () {
		var selected = items.filter( function ( item ) {
			return item.checked;
		} );
		if ( ! selected.length ) {
			return;
		}
		if ( ! window.confirm( iubAdmin.i18n.confirm ) ) {
			return;
		}

		scanBtn.disabled = true;
		compressBtn.disabled = true;
		progress.hidden = false;
		progressBar.style.width = '0%';

		var done = 0;
		var ok = 0;
		var failed = 0;
		var stillOver = 0;
		var saved = 0;

		function finish() {
			progressBar.style.width = '100%';
			summary.textContent = 'Done: ' + ok + ' compressed (' + fmt( saved ) + ' saved)' +
				( stillOver ? ', ' + stillOver + ' still over the limit' : '' ) +
				( failed ? ', ' + failed + ' failed' : '' ) + '.';
			scanBtn.disabled = false;
			updateCompressBtn();
		}

		function next() {
			if ( done >= selected.length ) {
				finish();
				return;
			}

			var item = selected[ done ];
			progressBar.style.width = Math.round( ( done / selected.length ) * 100 ) + '%';
			summary.textContent = 'Compressing ' + ( done + 1 ) + ' / ' + selected.length + '…';

			post( 'iub_compress', { id: item.id } ).then( function ( res ) {
				done++;

				if ( res && res.success ) {
					ok++;
					saved += res.data.before - res.data.after;
					item.size = res.data.after;
					var subnote = res.data.subsizes
						? ' +' + res.data.subsizes + ' sub-size' + ( res.data.subsizes > 1 ? 's' : '' )
						: '';
					if ( res.data.still_over ) {
						stillOver++;
						setStatus( item, 'warn', '✓ ' + fmt( res.data.after ) + ' — still over' + subnote );
					} else {
						setStatus( item, 'ok', '✓ ' + fmt( res.data.after ) + subnote );
					}
					if ( item.el ) {
						var sizeCell = item.el.querySelector( '.iub-size' );
						if ( sizeCell ) {
							sizeCell.textContent = fmt( item.size );
						}
					}
				} else {
					failed++;
					setStatus( item, 'err', msgOf( res, 'Failed.' ) );
				}

				next();
			} ).catch( function () {
				done++;
				failed++;
				setStatus( item, 'err', 'Network error.' );
				next();
			} );
		}

		next();
	} );
} )();