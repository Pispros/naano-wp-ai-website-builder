/**
 * Naano AI Builder — Settings page interactions.
 *
 * Previously inlined as a <script> block at the bottom of
 * templates/settings-page.php. Moved into a real JS file to comply with
 * the WordPress.org enqueue guideline.
 *
 * All ajax URLs, nonces, and translatable strings are passed in via
 * wp_localize_script() and read from window.naanoSettingsData.
 */
( function ( $ ) {
	$( function () {
		var data = window.naanoSettingsData || {};
		var ajaxUrl = data.ajaxUrl || '';
		var nonce = data.nonce || '';
		var i18n = data.i18n || {};

		// -----------------------------------------------------------------
		// Settings tab switching
		// -----------------------------------------------------------------
		var $tabs = $( '.naano-settings-tab-nav .nav-tab' );
		var $panels = $( '.naano-settings-panel' );

		function switchTab( tab ) {
			$tabs.removeClass( 'nav-tab-active' );
			$tabs.filter( '[data-naano-tab="' + tab + '"]' ).addClass( 'nav-tab-active' );
			$panels.hide();
			$( '#naano-panel-' + tab ).show();
			try {
				localStorage.setItem( 'naano_settings_tab', tab );
			} catch ( e ) {}
		}

		$tabs.on( 'click', function () {
			switchTab( $( this ).data( 'naano-tab' ) );
		} );

		try {
			var savedTab = localStorage.getItem( 'naano_settings_tab' );
			if ( savedTab && $( '#naano-panel-' + savedTab ).length ) {
				switchTab( savedTab );
			}
		} catch ( e ) {}

		// -----------------------------------------------------------------
		// Variable rows (key/value pairs for design variables)
		// -----------------------------------------------------------------
		$( '#naano-add-variable-btn' ).on( 'click', function () {
			var row =
				'<tr class="naano-variable-row">' +
					'<td><input type="text" name="naano_vars_keys[]" class="regular-text" placeholder="' +
					( i18n.varKeyPlaceholder || '' ) +
					'"></td>' +
					'<td><input type="text" name="naano_vars_values[]" class="regular-text" placeholder="' +
					( i18n.varValuePlaceholder || '' ) +
					'"></td>' +
					'<td><button type="button" class="button naano-remove-variable">' +
					( i18n.remove || 'Remove' ) +
					'</button></td>' +
				'</tr>';
			$( '#naano-variables-tbody' ).append( row );
		} );

		$( document ).on( 'click', '.naano-remove-variable', function () {
			$( this ).closest( 'tr' ).remove();
		} );

		// -----------------------------------------------------------------
		// Language rows (code/label pairs)
		// -----------------------------------------------------------------
		$( '#naano-add-language-btn' ).on( 'click', function () {
			var row =
				'<tr class="naano-language-row">' +
					'<td><input type="text" name="naano_lang_codes[]" class="regular-text" placeholder="' +
					( i18n.langCodePlaceholder || '' ) +
					'" style="max-width:100px;"></td>' +
					'<td><input type="text" name="naano_lang_labels[]" class="regular-text" placeholder="' +
					( i18n.langLabelPlaceholder || '' ) +
					'"></td>' +
					'<td><button type="button" class="button naano-remove-language">' +
					( i18n.remove || 'Remove' ) +
					'</button></td>' +
				'</tr>';
			$( '#naano-languages-tbody' ).append( row );
		} );

		$( document ).on( 'click', '.naano-remove-language', function () {
			$( this ).closest( 'tr' ).remove();
		} );

		// -----------------------------------------------------------------
		// Save global config
		// -----------------------------------------------------------------
		$( '#naano-save-global-config-btn' ).on( 'click', function () {
			var $btn = $( this );
			var $load = $( '#naano-save-global-loading' );
			var $result = $( '#naano-save-global-result' );

			$btn.prop( 'disabled', true );
			$load.show();
			$result.hide();

			$.post(
				ajaxUrl,
				{
					action: 'naano_save_global_config',
					nonce: nonce,
					initial_refinement_passes: $( '#naano_initial_refinement_passes' ).val(),
					update_refinement_passes: $( '#naano_update_refinement_passes' ).val()
				},
				function ( response ) {
					$load.hide();
					$btn.prop( 'disabled', false );
					$result.show();
					if ( response.success ) {
						$result.html( '<span class="naano-success">✅ ' + response.data.message + '</span>' );
					} else {
						$result.html( '<span class="naano-error">❌ ' + response.data.message + '</span>' );
					}
				}
			).fail( function () {
				$load.hide();
				$btn.prop( 'disabled', false );
				$result
					.show()
					.html(
						'<span class="naano-error">❌ ' + ( i18n.requestFailed || 'Request failed.' ) + '</span>'
					);
			} );
		} );

		// -----------------------------------------------------------------
		// Save API key (LLM provider)
		// -----------------------------------------------------------------
		$( '#naano-save-api-key-btn' ).on( 'click', function () {
			var $btn = $( this );
			var $load = $( '#naano-save-key-loading' );
			var $result = $( '#naano-save-key-result' );
			var apiKey = $( '#naano_api_key' ).val();

			if ( ! apiKey ) {
				$result
					.show()
					.html(
						'<span class="naano-error">⚠️ ' +
							( i18n.enterApiKey || 'Please enter an API key.' ) +
							'</span>'
					);
				$( '#naano_api_key' ).focus();
				return;
			}

			$btn.prop( 'disabled', true );
			$load.show();
			$result.hide();

			$.post(
				ajaxUrl,
				{
					action: 'naano_save_api_key',
					nonce: nonce,
					api_key: apiKey
				},
				function ( response ) {
					$load.hide();
					$btn.prop( 'disabled', false );
					$result.show();
					if ( response.success ) {
						$result.html( '<span class="naano-success">✅ ' + response.data.message + '</span>' );
					} else {
						$result.html( '<span class="naano-error">❌ ' + response.data.message + '</span>' );
					}
				}
			).fail( function () {
				$load.hide();
				$btn.prop( 'disabled', false );
				$result
					.show()
					.html(
						'<span class="naano-error">❌ ' + ( i18n.requestFailed || 'Request failed.' ) + '</span>'
					);
			} );
		} );

		// -----------------------------------------------------------------
		// Test LLM connection
		// -----------------------------------------------------------------
		$( '#naano-test-connection-btn' ).on( 'click', function () {
			var $btn = $( this );
			var $load = $( '#naano-test-loading' );
			var $result = $( '#naano-test-result' );
			var model = $( '#naano_model' ).val().trim();

			if ( ! model ) {
				$result
					.show()
					.html(
						'<span class="naano-error">⚠️ ' +
							( i18n.enterModel || 'Please enter a Model Override before testing.' ) +
							'</span>'
					);
				$( '#naano_model' ).focus();
				return;
			}

			$btn.prop( 'disabled', true );
			$load.show();
			$result.hide();

			$.post(
				ajaxUrl,
				{
					action: 'naano_test_connection',
					nonce: nonce,
					provider: $( '#naano_provider' ).val(),
					api_key: $( '#naano_api_key' ).val(),
					model: $( '#naano_model' ).val()
				},
				function ( response ) {
					$load.hide();
					$btn.prop( 'disabled', false );
					$result.show();
					if ( response.success ) {
						$result.html(
							'<span class="naano-success">✅ ' +
								( i18n.connected || 'Connected!' ) +
								' Model: ' +
								response.data.model +
								' — ' +
								response.data.latency_ms +
								'ms</span>'
						);
					} else {
						$result.html(
							'<span class="naano-error">❌ ' +
								( response.data.message || response.data.error ) +
								'</span>'
						);
					}
				}
			).fail( function () {
				$load.hide();
				$btn.prop( 'disabled', false );
				$result
					.show()
					.html(
						'<span class="naano-error">❌ ' + ( i18n.requestFailed || 'Request failed.' ) + '</span>'
					);
			} );
		} );

		// -----------------------------------------------------------------
		// Save Firecrawl API key
		// -----------------------------------------------------------------
		$( '#naano-save-firecrawl-key-btn' ).on( 'click', function () {
			var $btn = $( this );
			var $load = $( '#naano-save-firecrawl-loading' );
			var $result = $( '#naano-save-firecrawl-result' );
			var apiKey = $( '#naano_firecrawl_api_key' ).val();

			if ( ! apiKey ) {
				$result
					.show()
					.html(
						'<span class="naano-error">⚠️ ' +
							( i18n.enterApiKey || 'Please enter an API key.' ) +
							'</span>'
					);
				$( '#naano_firecrawl_api_key' ).focus();
				return;
			}

			$btn.prop( 'disabled', true );
			$load.show();
			$result.hide();

			$.post(
				ajaxUrl,
				{
					action: 'naano_save_firecrawl_key',
					nonce: nonce,
					api_key: apiKey
				},
				function ( response ) {
					$load.hide();
					$btn.prop( 'disabled', false );
					$result.show();
					if ( response.success ) {
						$result.html( '<span class="naano-success">✅ ' + response.data.message + '</span>' );
					} else {
						$result.html( '<span class="naano-error">❌ ' + response.data.message + '</span>' );
					}
				}
			).fail( function () {
				$load.hide();
				$btn.prop( 'disabled', false );
				$result
					.show()
					.html(
						'<span class="naano-error">❌ ' + ( i18n.requestFailed || 'Request failed.' ) + '</span>'
					);
			} );
		} );

		// -----------------------------------------------------------------
		// Test Firecrawl connection
		// -----------------------------------------------------------------
		$( '#naano-test-firecrawl-btn' ).on( 'click', function () {
			var $btn = $( this );
			var $load = $( '#naano-test-firecrawl-loading' );
			var $result = $( '#naano-test-firecrawl-result' );
			var apiKey = $( '#naano_firecrawl_api_key' ).val();

			if ( ! apiKey ) {
				$result
					.show()
					.html(
						'<span class="naano-error">⚠️ ' +
							( i18n.enterApiKeyFirst || 'Please enter an API key first.' ) +
							'</span>'
					);
				$( '#naano_firecrawl_api_key' ).focus();
				return;
			}

			$btn.prop( 'disabled', true );
			$load.show();
			$result.hide();

			$.post(
				ajaxUrl,
				{
					action: 'naano_test_firecrawl',
					nonce: nonce,
					api_key: apiKey
				},
				function ( response ) {
					$load.hide();
					$btn.prop( 'disabled', false );
					$result.show();
					if ( response.success ) {
						$result.html(
							'<span class="naano-success">✅ ' +
								response.data.message +
								' — ' +
								response.data.latency_ms +
								'</span>'
						);
					} else {
						$result.html(
							'<span class="naano-error">❌ ' +
								( response.data.message || response.data.error ) +
								'</span>'
						);
					}
				}
			).fail( function () {
				$load.hide();
				$btn.prop( 'disabled', false );
				$result
					.show()
					.html(
						'<span class="naano-error">❌ ' + ( i18n.requestFailed || 'Request failed.' ) + '</span>'
					);
			} );
		} );
		// -----------------------------------------------------------------
		// Skills: chunked upload + compile + AI compress + cache prewarm
		// -----------------------------------------------------------------
		function naanoSkillStatus( text, isError ) {
			$( '#naano-skill-status' ).html(
				text
					? '<span class="' + ( isError ? 'naano-error' : 'naano-success' ) + '">' + text + '</span>'
					: ''
			);
		}

		function naanoSkillProgress( text ) {
			if ( text ) {
				$( '#naano-skill-progress-text' ).text( text );
				$( '#naano-skill-progress-wrap' ).show();
			} else {
				$( '#naano-skill-progress-wrap' ).hide();
			}
		}

		function naanoSkillPostForm( action, fields ) {
			return new Promise( function ( resolve, reject ) {
				var fd = new FormData();
				fd.append( 'action', action );
				fd.append( 'nonce', nonce );
				Object.keys( fields || {} ).forEach( function ( key ) {
					var val = fields[ key ];
					if ( val && typeof val === 'object' && typeof Blob !== 'undefined' && val instanceof Blob ) {
						fd.append( key, val, val.name || 'chunk' );
					} else {
						fd.append( key, val );
					}
				} );
				$.ajax( {
					url: ajaxUrl,
					type: 'POST',
					data: fd,
					processData: false,
					contentType: false,
					dataType: 'json'
				} )
					.done( function ( response ) {
						if ( response && response.success ) {
							resolve( response.data || {} );
						} else {
							reject(
								new Error(
									( response && response.data && response.data.message ) ||
										( i18n.requestFailed || 'Request failed.' )
								)
							);
						}
					} )
					.fail( function () {
						reject( new Error( i18n.requestFailed || 'Request failed.' ) );
					} );
			} );
		}

		$( '#naano-skill-upload-btn' ).on( 'click', function () {
			var $btn = $( this );
			var $input = $( '#naano-skill-file' );
			var file = $input[ 0 ] && $input[ 0 ].files && $input[ 0 ].files[ 0 ];
			if ( ! file || ! /\.(zip|skill)$/i.test( file.name ) ) {
				naanoSkillStatus(
					'⚠️ ' + ( i18n.skillsSelectFile || 'Please select a .zip or .skill skill archive.' ),
					true
				);
				return;
			}

			var aiCompress = $( '#naano-skill-ai-compress' ).is( ':checked' );
			$btn.prop( 'disabled', true );
			naanoSkillStatus( '', false );

			naanoSkillPostForm( 'naano_skill_upload_init', {
				filename: file.name,
				size: file.size
			} )
				.then( function ( init ) {
					var chunkSize = init.chunk_size || 1048576;
					var total = file.size;
					var offset = 0;
					var index = 0;
					naanoSkillProgress( i18n.skillsUploading || 'Uploading archive…' );

					function uploadNext() {
						if ( offset >= total ) {
							return Promise.resolve();
						}
						var slice = file.slice( offset, Math.min( offset + chunkSize, total ) );
						var blob = new Blob( [ slice ], { type: 'application/octet-stream' } );
						return naanoSkillPostForm( 'naano_skill_upload_chunk', {
							token: init.token,
							index: index,
							chunk: blob
						} ).then( function () {
							offset += slice.size;
							index++;
							var pct = total > 0 ? Math.round( ( offset / total ) * 100 ) : 100;
							naanoSkillProgress(
								( i18n.skillsUploading || 'Uploading archive…' ) + ' ' + pct + '%'
							);
							return uploadNext();
						} );
					}

					return uploadNext().then( function () {
						naanoSkillProgress(
							i18n.skillsProcessing || 'Extracting and compiling skill…'
						);
						return naanoSkillPostForm( 'naano_skill_finalize_upload', {
							token: init.token,
							filename: file.name
						} );
					} );
				} )
				.then( function ( finalized ) {
					if ( finalized.html ) {
						$( '#naano-skills-list' ).html( finalized.html );
					}
					var ids = Array.isArray( finalized.skills ) ? finalized.skills : [];
					var finalErrors = Array.isArray( finalized.errors ) ? finalized.errors : [];
					naanoSkillStatus(
						( finalErrors.length ? '⚠️ ' : '✅ ' ) +
							( finalized.message || i18n.skillsDone || 'Skill ready.' ) +
							( finalErrors.length ? ' ' + finalErrors.join( ' ' ) : '' ),
						finalErrors.length > 0
					);

					var chain = Promise.resolve();
					if ( aiCompress && ids.length ) {
						ids.forEach( function ( id ) {
							chain = chain.then( function () {
								naanoSkillProgress(
									i18n.skillsCompressing || 'Compressing skill with AI…'
								);
								return naanoSkillPostForm( 'naano_skill_compress_ai', {
									skill_id: id
								} )
									.then( function ( res ) {
										if ( res.html ) {
											$( '#naano-skills-list' ).html( res.html );
										}
										if ( res.message ) {
											naanoSkillStatus( '✅ ' + res.message, false );
										}
									} )
									.catch( function ( err ) {
										naanoSkillStatus( '❌ ' + err.message, true );
									} );
							} );
						} );
					}

					return chain
						.then( function () {
							naanoSkillProgress(
								i18n.skillsPrewarming || 'Prewarming provider prompt cache…'
							);
							return naanoSkillPostForm( 'naano_skill_prewarm_cache', {} );
						} )
						.then( function ( warm ) {
							if ( warm.message ) {
								$( '#naano-skill-cache-status' ).html(
									'<span class="naano-success">✅ ' + warm.message + '</span>'
								);
							}
						} )
						.catch( function ( err ) {
							$( '#naano-skill-cache-status' ).html(
								'<span class="naano-error">❌ ' + err.message + '</span>'
							);
						} );
				} )
				.catch( function ( err ) {
					naanoSkillStatus( '❌ ' + err.message, true );
				} )
				.finally( function () {
					naanoSkillProgress( '' );
					$btn.prop( 'disabled', false );
				} );
		} );

		$( document ).on( 'change', '.naano-skill-toggle', function () {
			var $cb = $( this );
			var id = $cb.data( 'skill-id' );
			naanoSkillPostForm( 'naano_skill_toggle', {
				skill_id: id,
				enabled: $cb.is( ':checked' ) ? '1' : '0'
			} )
				.then( function ( res ) {
					if ( res.html ) {
						$( '#naano-skills-list' ).html( res.html );
					}
					if ( res.message ) {
						naanoSkillStatus( '✅ ' + res.message, false );
					}
				} )
				.catch( function ( err ) {
					naanoSkillStatus( '❌ ' + err.message, true );
				} );
		} );

		$( document ).on( 'click', '.naano-skill-delete', function () {
			var id = $( this ).data( 'skill-id' );
			if ( ! window.confirm( i18n.skillsConfirmDelete || 'Delete this skill and all its files?' ) ) {
				return;
			}
			naanoSkillPostForm( 'naano_skill_delete', { skill_id: id } )
				.then( function ( res ) {
					if ( res.html ) {
						$( '#naano-skills-list' ).html( res.html );
					}
					if ( res.message ) {
						naanoSkillStatus( '✅ ' + res.message, false );
					}
				} )
				.catch( function ( err ) {
					naanoSkillStatus( '❌ ' + err.message, true );
				} );
		} );

		$( '#naano-skill-sync-btn' ).on( 'click', function () {
			var $btn = $( this );
			$btn.prop( 'disabled', true );
			$( '#naano-skill-sync-loading' ).show();
			naanoSkillPostForm( 'naano_skill_sync_artifacts', {} )
				.then( function ( res ) {
					if ( res.html ) {
						$( '#naano-skills-list' ).html( res.html );
					}
					if ( res.message ) {
						naanoSkillStatus( '✅ ' + res.message, false );
					}
				} )
				.catch( function ( err ) {
					naanoSkillStatus( '❌ ' + err.message, true );
				} )
				.finally( function () {
					$btn.prop( 'disabled', false );
					$( '#naano-skill-sync-loading' ).hide();
				} );
		} );

		$( '#naano-skill-prewarm-btn' ).on( 'click', function () {
			var $btn = $( this );
			$btn.prop( 'disabled', true );
			$( '#naano-skill-prewarm-loading' ).show();
			naanoSkillPostForm( 'naano_skill_prewarm_cache', {} )
				.then( function ( res ) {
					$( '#naano-skill-cache-status' ).html(
						'<span class="naano-success">✅ ' +
							( res.message || 'Prompt cache prewarmed.' ) +
							'</span>'
					);
				} )
				.catch( function ( err ) {
					$( '#naano-skill-cache-status' ).html(
						'<span class="naano-error">❌ ' + err.message + '</span>'
					);
				} )
				.finally( function () {
					$btn.prop( 'disabled', false );
					$( '#naano-skill-prewarm-loading' ).hide();
				} );
		} );
	} );
} )( jQuery );
