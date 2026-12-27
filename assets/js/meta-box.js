/**
 * Recurring Events meta box behavior: shows only the field group relevant
 * to the selected pattern, auto-refreshes the preview (via admin-ajax,
 * debounced) whenever a recurrence field changes, makes "Save and create
 * events" work in the block editor, and asks for confirmation before
 * "Update future recurring events" and "Detach from series". Degrades
 * gracefully: with JavaScript off, every field group stays visible, the
 * preview shows the state from the last save, "Save and create events"
 * stays a plain submit button, and the confirm-protected actions run
 * without the confirmation step.
 */
( function () {
	'use strict';

	function groupFor( pattern ) {
		if ( 'weekly' === pattern || 'biweekly' === pattern ) {
			return 'weekly';
		}
		if ( 'monthly' === pattern || 'bimonthly' === pattern ) {
			return 'monthly';
		}
		if ( 'custom' === pattern ) {
			return 'custom';
		}
		return '';
	}

	function updateVisibility( box ) {
		var patternSelect = box.querySelector( '#encore-pattern' );
		var pattern = patternSelect ? patternSelect.value : 'none';
		var activeGroup = groupFor( pattern );

		box.querySelectorAll( '.encore-field-group[data-encore-for]' ).forEach( function ( el ) {
			var key = el.getAttribute( 'data-encore-for' );
			if ( 'cron-mode' === key ) {
				return; // Controlled separately below.
			}
			el.hidden = key !== activeGroup;
		} );

		box.querySelectorAll( '.encore-recurring-only' ).forEach( function ( el ) {
			el.hidden = 'none' === pattern;
		} );

		var bimonthlyNote = box.querySelector( '[data-encore-for="bimonthly"]' );
		if ( bimonthlyNote ) {
			bimonthlyNote.hidden = 'bimonthly' !== pattern;
		}

		var cronMode = box.querySelector( '.encore-field-group[data-encore-for="cron-mode"]' );
		var cronRadio = box.querySelector( 'input[name="encore[creation_mode]"][value="cron"]' );
		if ( cronMode && cronRadio ) {
			cronMode.hidden = ! cronRadio.checked;
		}
	}

	function collectConfig( box ) {
		var data = new FormData();
		box.querySelectorAll( '[name^="encore["]' ).forEach( function ( el ) {
			var name = el.name.replace( /^encore\[/, '' ).replace( /\]$/, '' );
			if ( 'checkbox' === el.type || 'radio' === el.type ) {
				if ( el.checked ) {
					data.append( 'config[' + name + ']', el.value );
				}
			} else {
				data.append( 'config[' + name + ']', el.value );
			}
		} );
		return data;
	}

	function refreshPreview( box ) {
		if ( 'undefined' === typeof EncoreMetaBox ) {
			return;
		}
		var output = box.querySelector( '#encore-preview-output' );
		if ( ! output ) {
			return;
		}

		var data = collectConfig( box );
		data.append( 'action', 'encore_preview' );
		data.append( 'nonce', EncoreMetaBox.nonce );
		data.append( 'post_id', EncoreMetaBox.postId );

		output.setAttribute( 'aria-busy', 'true' );

		fetch( EncoreMetaBox.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( json && json.success && json.data && 'string' === typeof json.data.html ) {
					output.innerHTML = json.data.html;
				} else {
					output.textContent = EncoreMetaBox.previewError;
				}
			} )
			.catch( function () {
				output.textContent = EncoreMetaBox.previewError;
			} )
			.finally( function () {
				output.removeAttribute( 'aria-busy' );
			} );
	}

	/**
	 * Wait for a block-editor save (started, then finished) and run a
	 * callback once. Guards against wp.data.subscribe's immediate first
	 * call firing before isSavingPost() has actually flipped to true.
	 *
	 * @param {Function} fn Callback run once the save completes.
	 */
	function afterBlockEditorSave( fn ) {
		var started = false;
		var unsubscribe = wp.data.subscribe( function () {
			var editor = wp.data.select( 'core/editor' );
			if ( ! editor ) {
				return;
			}
			var saving = editor.isSavingPost();
			if ( saving ) {
				started = true;
			} else if ( started ) {
				unsubscribe();
				fn();
			}
		} );
	}

	function isBlockEditor() {
		return 'undefined' !== typeof wp
			&& wp.data
			&& 'function' === typeof wp.data.select
			&& !! wp.data.select( 'core/editor' );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var box = document.getElementById( 'encore-meta-box' );
		if ( ! box ) {
			return;
		}

		updateVisibility( box );

		var previewTimer = null;
		function debouncedPreview() {
			if ( previewTimer ) {
				window.clearTimeout( previewTimer );
			}
			var delay = ( 'undefined' !== typeof EncoreMetaBox && EncoreMetaBox.previewDebounce ) ? EncoreMetaBox.previewDebounce : 400;
			previewTimer = window.setTimeout( function () {
				refreshPreview( box );
			}, delay );
		}

		box.addEventListener( 'change', function () {
			updateVisibility( box );
		} );
		box.querySelectorAll( '[name^="encore["]' ).forEach( function ( field ) {
			field.addEventListener( 'input', debouncedPreview );
			field.addEventListener( 'change', debouncedPreview );
		} );

		// "Save and create events": a hidden field carries the flag the
		// server checks (encore_run_now_inline). In the classic editor the
		// button is a normal submit control and this is unnecessary; in the
		// block editor a real form submit is intercepted (or may navigate
		// away) so the click is redirected to wp.data instead.
		var runNowButton = box.querySelector( '#encore-save-and-create-events' );
		var runNowFlag = box.querySelector( '#encore-run-now-flag' );
		if ( runNowButton && runNowFlag ) {
			runNowButton.addEventListener( 'click', function ( event ) {
				if ( ! isBlockEditor() ) {
					return; // Classic editor: let the native submit proceed.
				}
				event.preventDefault();
				runNowFlag.value = '1';
				afterBlockEditorSave( function () {
					runNowFlag.value = '';
				} );
				wp.data.dispatch( 'core/editor' ).savePost();
			} );
		}

		box.querySelectorAll( '[data-encore-confirm]' ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( event ) {
				// eslint-disable-next-line no-alert
				if ( ! window.confirm( link.getAttribute( 'data-encore-confirm' ) ) ) {
					event.preventDefault();
				}
			} );
		} );
	} );
} )();
