/**
 * FoundFirst Growth Hub: the Free Google Profile Check ([growthhub_listing_check]).
 *
 * Talks only to this site's own REST routes (data-endpoint), never to Growth Hub or Google.
 * Everything from the server is written with textContent, never as HTML. Nothing is stored in the
 * browser (no cookies, no storage). Analytics events carry no personal data.
 */
( function ( window, document ) {
	'use strict';

	var FORM_NAME = 'Google listing check';
	var REQUEST_TIMEOUT_MS = 20000;
	var TOKEN_WAIT_MS = 20000;
	// Cloudflare's tokens last 5 minutes and work once; get a new one before 4.
	var TOKEN_MAX_AGE_MS = 240000;

	var MESSAGES = {
		invalid: 'Type your business name, and the city and state.',
		not_found: 'We couldn\'t find that business on Google. Check the spelling and add the city and state. If you don\'t have a Google Profile yet, that\'s the first thing to fix.',
		too_many_checks: 'That\'s a lot of checks. Try again in an hour.',
		too_many_tries: 'That\'s all the other matches we can show for this check. Try a new check with the full business name and the city.',
		not_offered: 'That listing isn\'t available anymore. Run a new check.',
		busy: 'The instant check is taking a break. Text or email us your business name and we\'ll look at your Google Profile ourselves.',
		bot_check_failed: 'We couldn\'t confirm you\'re a person. Reload the page and try again.',
		report_invalid: 'Please enter your name and a valid email address.',
		expired: 'That check has timed out. Run it again, then send this form.',
		too_many_reports: 'That\'s a lot of reports. Try again in an hour.',
		report_failed: 'That didn\'t go through. Please try again in a minute.',
	};

	var CHECK_LABELS = [
		[ 'rating', 'Rating' ],
		[ 'reviews', 'Reviews' ],
		[ 'photos', 'Photos' ],
		[ 'hours', 'Hours' ],
		[ 'website', 'Website' ],
		[ 'category', 'Main category' ],
	];

	// ---- Helpers (also used by the tests) ----

	function ordinal( number ) {
		var n = Math.abs( parseInt( number, 10 ) ) || 0;
		var tens = n % 100;
		var suffix = 'th';
		if ( tens < 11 || tens > 13 ) {
			suffix = { 1: 'st', 2: 'nd', 3: 'rd' }[ n % 10 ] || 'th';
		}
		return n + suffix;
	}

	// +17015550100 → 701-555-0100.
	function formatPhone( number ) {
		var digits = String( number || '' ).replace( /\D+/g, '' ).replace( /^1(?=\d{10}$)/, '' );
		return 10 === digits.length ? digits.slice( 0, 3 ) + '-' + digits.slice( 3, 6 ) + '-' + digits.slice( 6 ) : String( number || '' );
	}

	// Only a phone number and an email address make it into a link, so a link can't run script.
	function smsHref( number, body ) {
		var digits = String( number || '' ).replace( /[^\d+]/g, '' );
		if ( ! /^\+?\d{10,15}$/.test( digits ) ) {
			return '';
		}
		return 'sms:' + digits + ( body ? '?&body=' + encodeURIComponent( body ) : '' );
	}

	function mailtoHref( email, subject ) {
		var address = String( email || '' ).trim();
		if ( ! /^[^\s@<>"',;:]+@[^\s@<>"',;:]+\.[^\s@<>"',;:]+$/.test( address ) ) {
			return '';
		}
		return 'mailto:' + address + ( subject ? '?subject=' + encodeURIComponent( subject ) : '' );
	}

	// The shortcode's number and email win over the business's settings in Growth Hub.
	function contactFor( root, contact ) {
		contact = contact && 'object' === typeof contact ? contact : {};
		return {
			text_number: root.getAttribute( 'data-text-number' ) || contact.text_number || '',
			email: root.getAttribute( 'data-email' ) || contact.email || '',
			text_body: contact.text_body || 'Hi, I ran the Google Profile Check. Can you help?',
			email_subject: contact.email_subject || 'Google Profile Check',
		};
	}

	/**
	 * Whether the widget's token can still be sent: issued less than 4 minutes ago, not marked
	 * expired by Turnstile, and the tab hasn't been in the background since (a phone may have
	 * frozen the page, so Turnstile couldn't refresh it).
	 */
	function tokenIsFresh( issuedAt, hiddenAt, now, expired ) {
		if ( expired || ! issuedAt ) {
			return false;
		}
		if ( hiddenAt && hiddenAt >= issuedAt ) {
			return false;
		}
		return now - issuedAt < TOKEN_MAX_AGE_MS;
	}

	/**
	 * One quiet retry with a new token when Cloudflare said the token was invalid, expired or
	 * already used (Growth Hub's reason "stale").
	 */
	function shouldRetryBotCheck( answer, retried ) {
		return ! retried && !! answer && 422 === answer.status && !! answer.body
			&& 'bot_check_failed' === answer.body.error && 'stale' === answer.body.reason;
	}

	// What goes with a check's follow-up requests: which check, and the proof its answer came with.
	function withCheck( data, fields ) {
		var body = { uuid: data.uuid || '', proof: data.proof || '' };
		Object.keys( fields || {} ).forEach( function ( key ) {
			body[ key ] = fields[ key ];
		} );
		return body;
	}

	// The message under the report form when it didn't go through.
	function reportMessage( answer ) {
		var code = answer.body && answer.body.error;
		if ( 'expired' === code || 'too_many_reports' === code ) {
			return MESSAGES[ code ];
		}
		return 422 === answer.status ? MESSAGES.report_invalid : MESSAGES.report_failed;
	}

	window.ffghListingCheck = {
		withCheck: withCheck,
		reportMessage: reportMessage,
		ordinal: ordinal,
		tokenIsFresh: tokenIsFresh,
		shouldRetryBotCheck: shouldRetryBotCheck,
		contactLine: function ( root, contact ) {
			return contactLine( root, contact );
		},
		formatPhone: formatPhone,
		smsHref: smsHref,
		mailtoHref: mailtoHref,
		contactFor: contactFor,
	};

	// ---- Analytics: the site's own dataLayer / gtag, as assets/tracking.js does ----

	function hasGtm() {
		var containers = window.google_tag_manager;
		if ( ! containers || 'object' !== typeof containers ) {
			return false;
		}
		for ( var key in containers ) {
			if ( Object.prototype.hasOwnProperty.call( containers, key ) && 0 === key.indexOf( 'GTM-' ) ) {
				return true;
			}
		}
		return false;
	}

	function track( root, name, params ) {
		try {
			if ( '1' !== root.getAttribute( 'data-analytics' ) ) {
				return;
			}
			params.page_path = ( window.location && window.location.pathname ) || '/';
			var entry = { event: name };
			for ( var key in params ) {
				entry[ key ] = params[ key ];
			}
			window.dataLayer = window.dataLayer || [];
			window.dataLayer.push( entry );
			if ( ! hasGtm() && 'function' === typeof window.gtag ) {
				window.gtag( 'event', name, params );
			}
		} catch ( e ) {
			// Never break the page.
		}
	}

	// ---- DOM ----

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text && null !== text ) {
			node.textContent = String( text );
		}
		return node;
	}

	function buttonLabel( root, node, text ) {
		if ( '1' === root.getAttribute( 'data-elementor' ) ) {
			node.className += ' elementor-button';
			var wrapper = el( 'span', 'elementor-button-content-wrapper' );
			wrapper.appendChild( el( 'span', 'elementor-button-text', text ) );
			node.appendChild( wrapper );
		} else {
			node.textContent = text;
		}
		return node;
	}

	function table( rows, head ) {
		var node = el( 'table', 'ffgh-listing-check__table' );
		if ( head ) {
			var thead = el( 'thead' );
			var headRow = el( 'tr' );
			head.forEach( function ( text ) {
				var th = el( 'th', '', text );
				th.setAttribute( 'scope', 'col' );
				headRow.appendChild( th );
			} );
			thead.appendChild( headRow );
			node.appendChild( thead );
		}
		var body = el( 'tbody' );
		rows.forEach( function ( cells ) {
			var tr = el( 'tr', cells.className || '' );
			cells.forEach( function ( text, index ) {
				var cell = el( 0 === index ? 'th' : 'td', '', null === text || undefined === text ? '–' : text );
				if ( 0 === index ) {
					cell.setAttribute( 'scope', 'row' );
				}
				tr.appendChild( cell );
			} );
			body.appendChild( tr );
		} );
		node.appendChild( body );
		return node;
	}

	function credit( credits ) {
		var names = [ 'Google Maps' ].concat( Array.isArray( credits ) ? credits.filter( function ( name ) {
			return 'string' === typeof name && '' !== name;
		} ) : [] );
		return el( 'p', 'ffgh-listing-check__credit', names.join( ' · ' ) );
	}

	function contactButtons( root, contact ) {
		var details = contactFor( root, contact );
		var box = el( 'div', 'ffgh-listing-check__contact' );
		var sms = smsHref( details.text_number, details.text_body );
		var mail = mailtoHref( details.email, details.email_subject );

		[ [ sms, 'Text us', 'text' ], [ mail, 'Email us', 'email' ] ].forEach( function ( item ) {
			if ( ! item[ 0 ] ) {
				return;
			}
			var link = buttonLabel( root, el( 'a', 'ffgh-listing-check__button' ), item[ 1 ] );
			link.setAttribute( 'href', item[ 0 ] );
			link.addEventListener( 'click', function () {
				track( root, 'listing_check_contact', { method: item[ 2 ] } );
			} );
			box.appendChild( link );
		} );

		// A text link often does nothing on a computer, so show the number too.
		if ( sms ) {
			box.appendChild( el( 'p', 'ffgh-listing-check__or', 'or text ' + formatPhone( details.text_number ) ) );
		}

		return box;
	}

	// One small line under the report form: "Rather talk it through? Text us or email us".
	function contactLine( root, contact ) {
		var details = contactFor( root, contact );
		var links = [
			[ smsHref( details.text_number, details.text_body ), 'Text us', 'text' ],
			[ mailtoHref( details.email, details.email_subject ), 'email us', 'email' ],
		].filter( function ( item ) {
			return '' !== item[ 0 ];
		} );

		if ( 0 === links.length ) {
			return null;
		}

		var line = el( 'p', 'ffgh-listing-check__talk', 'Rather talk it through? ' );
		links.forEach( function ( item, index ) {
			if ( 1 === index ) {
				line.appendChild( document.createTextNode( ' or ' ) );
			}
			// "Email us" when it's the only link, so the line still starts its sentence right.
			var text = 0 === index ? item[ 1 ].charAt( 0 ).toUpperCase() + item[ 1 ].slice( 1 ) : item[ 1 ];
			var link = el( 'a', 'ffgh-listing-check__talk-link', text );
			link.setAttribute( 'href', item[ 0 ] );
			link.addEventListener( 'click', function () {
				track( root, 'listing_check_contact', { method: item[ 2 ] } );
			} );
			line.appendChild( link );
		} );

		return line;
	}

	// The page's body gets ffgh-has-result while a real result shows (the page can hide a sample).
	function markResult( showing ) {
		try {
			if ( document.body && document.body.classList ) {
				document.body.classList[ showing ? 'add' : 'remove' ]( 'ffgh-has-result' );
			}
		} catch ( e ) {
			// Never break the page.
		}
	}

	// ---- Talking to the site ----

	function post( url, body ) {
		var controller = 'function' === typeof window.AbortController ? new window.AbortController() : null;
		var timer = controller ? window.setTimeout( function () {
			controller.abort();
		}, REQUEST_TIMEOUT_MS ) : null;

		return window.fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify( body ),
			signal: controller ? controller.signal : undefined,
		} ).then( function ( response ) {
			return response.json().then( function ( json ) {
				return { status: response.status, body: json && 'object' === typeof json ? json : {} };
			}, function () {
				return { status: response.status, body: {} };
			} );
		} ).catch( function () {
			return { status: 0, body: {} };
		} ).then( function ( result ) {
			if ( timer ) {
				window.clearTimeout( timer );
			}
			return result;
		} );
	}

	function pageUrl() {
		return window.location ? window.location.origin + window.location.pathname : '';
	}

	// ---- One check on the page ----

	function init( root ) {
		if ( root.ffghReady ) {
			return;
		}
		root.ffghReady = true;

		var endpoint = root.getAttribute( 'data-endpoint' ) || '';
		var form = root.querySelector( '.ffgh-listing-check__form' );
		var result = root.querySelector( '.ffgh-listing-check__result' );
		var report = root.querySelector( '.ffgh-listing-check__report' );
		var done = root.querySelector( '.ffgh-listing-check__done' );
		var holder = root.querySelector( '.ffgh-listing-check__turnstile' );
		var state = { check: null, widget: null, busy: false, talk: null, after: null, tokenAt: 0, hiddenAt: 0 };

		if ( ! form || ! result || ! endpoint ) {
			return;
		}

		form.hidden = false;
		renderTurnstile();

		// A tab in the background (or restored from the back/forward cache) may hold a dead token.
		document.addEventListener( 'visibilitychange', function () {
			if ( document.hidden ) {
				state.hiddenAt = Date.now();
			}
		} );
		window.addEventListener( 'pageshow', function ( event ) {
			if ( event && event.persisted ) {
				state.hiddenAt = Date.now();
			}
		} );

		function renderTurnstile( tries ) {
			tries = tries || 0;
			if ( ! holder ) {
				return;
			}
			if ( ! window.turnstile || 'function' !== typeof window.turnstile.render ) {
				if ( tries < 100 ) {
					window.setTimeout( function () {
						renderTurnstile( tries + 1 );
					}, 200 );
				}
				return;
			}
			try {
				state.widget = window.turnstile.render( holder, {
					sitekey: holder.getAttribute( 'data-sitekey' ),
					appearance: 'interaction-only',
					action: 'listing-check',
					'refresh-expired': 'auto',
					callback: function () {
						state.tokenAt = Date.now();
					},
					'expired-callback': function () {
						state.tokenAt = 0;
					},
				} );
			} catch ( e ) {
				state.widget = null;
			}
		}

		function token() {
			try {
				return null !== state.widget && window.turnstile ? window.turnstile.getResponse( state.widget ) || '' : '';
			} catch ( e ) {
				return '';
			}
		}

		// The token is ready a moment after the page loads (or after the visitor taps the box).
		function waitForToken( started ) {
			return new Promise( function ( resolve ) {
				( function poll() {
					var value = token();
					if ( value || Date.now() - started > TOKEN_WAIT_MS ) {
						resolve( value );
						return;
					}
					window.setTimeout( poll, 250 );
				}() );
			} );
		}

		function isExpired() {
			try {
				return null !== state.widget && !! window.turnstile && 'function' === typeof window.turnstile.isExpired
					&& !! window.turnstile.isExpired( state.widget );
			} catch ( e ) {
				return false;
			}
		}

		// The current token if it's still good, or a new one.
		function freshToken() {
			var value = token();
			if ( value && tokenIsFresh( state.tokenAt, state.hiddenAt, Date.now(), isExpired() ) ) {
				return Promise.resolve( value );
			}
			if ( value ) {
				resetTurnstile();
			}
			return waitForToken( Date.now() );
		}

		function resetTurnstile() {
			state.tokenAt = 0;
			try {
				if ( null !== state.widget && window.turnstile ) {
					window.turnstile.reset( state.widget );
				}
			} catch ( e ) {
				// A new check will say "reload the page".
			}
		}

		function message( target, text ) {
			var node = target.querySelector( '.ffgh-listing-check__message' );
			if ( node ) {
				node.textContent = text || '';
				node.hidden = ! text;
			}
		}

		function setBusy( target, busy, label ) {
			state.busy = busy;
			var button = target.querySelector( 'button[type="submit"]' );
			if ( button ) {
				button.disabled = busy;
				button.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
			}
			target.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
			if ( label ) {
				message( target, '' );
			}
		}

		function show( nodes ) {
			// The report form and its "on the way" message live inside a result while one shows;
			// put them back (hidden) before the result is cleared.
			[ report, done ].forEach( function ( node ) {
				if ( node && node.parentNode === result ) {
					root.appendChild( node );
				}
			} );
			while ( result.firstChild ) {
				result.removeChild( result.firstChild );
			}
			nodes.forEach( function ( node ) {
				if ( node ) {
					result.appendChild( node );
				}
			} );
			try {
				result.focus( { preventScroll: false } );
			} catch ( e ) {
				result.focus();
			}
		}

		function hideReport() {
			if ( report ) {
				report.hidden = true;
			}
			if ( done ) {
				done.hidden = true;
			}
		}

		function notYours( data ) {
			var button = el( 'button', 'ffgh-listing-check__link', 'Not your business?' );
			button.setAttribute( 'type', 'button' );
			button.addEventListener( 'click', function () {
				if ( state.busy ) {
					return;
				}
				button.disabled = true;
				post( endpoint + '/match', withCheck( data ) ).then( function ( answer ) {
					button.disabled = false;
					if ( 200 === answer.status && answer.body.data && Array.isArray( answer.body.data.matches ) ) {
						showMatches( answer.body.data );
					} else {
						showError( answer );
					}
				} );
			} );
			return button;
		}

		function business( data ) {
			var info = data.business || {};
			var nodes = [ el( 'h3', 'ffgh-listing-check__name', info.name || '' ) ];
			var line = el( 'p', 'ffgh-listing-check__address' );
			if ( info.address ) {
				line.appendChild( document.createTextNode( info.address + ' · ' ) );
			}
			line.appendChild( notYours( data ) );
			nodes.push( line );
			return nodes;
		}

		function showFound( data ) {
			var nodes = business( data );

			var score = el( 'p', 'ffgh-listing-check__score' );
			score.appendChild( el( 'strong', '', 'Your Google Profile Score: ' + data.score + '/100' ) );
			if ( data.label ) {
				score.appendChild( el( 'span', 'ffgh-listing-check__label', data.label ) );
			}
			nodes.push( score );

			var checks = data.checks || {};
			nodes.push( table( CHECK_LABELS.map( function ( item ) {
				return [ item[ 1 ], checks[ item[ 0 ] ] ];
			} ) ) );

			// The report form right after the score and checks, then one small contact line.
			// After sending, the form makes way for the "on the way" message and two buttons.
			state.talk = contactLine( root, data.contact );
			state.after = contactButtons( root, data.contact );
			state.after.className += ' ffgh-listing-check__after';
			state.after.hidden = true;
			nodes.push( report, state.talk, done, state.after );

			var comparison = data.comparison;
			if ( comparison && Array.isArray( comparison.competitors ) ) {
				nodes.push( el( 'h4', 'ffgh-listing-check__subheading', 'You and the top 3 nearby' ) );
				var where = el( 'p' );
				where.appendChild( document.createTextNode( 'When we searched "' + comparison.query + '", you ' ) );
				if ( comparison.position ) {
					where.appendChild( document.createTextNode( 'came up about ' ) );
					where.appendChild( el( 'strong', '', ordinal( comparison.position ) ) );
					where.appendChild( document.createTextNode( '.' ) );
				} else {
					where.appendChild( el( 'strong', '', 'weren\'t in the first 20 results' ) );
					where.appendChild( document.createTextNode( '.' ) );
				}
				nodes.push( where );

				var you = comparison.you || {};
				var rows = comparison.competitors.map( function ( competitor ) {
					return [ competitor.name, competitor.rating, competitor.reviews, competitor.photos ];
				} );
				var youRow = [ 'You', you.rating, you.reviews, you.photos ];
				youRow.className = 'ffgh-listing-check__you';
				rows.push( youRow );
				nodes.push( table( rows, [ '', 'Rating', 'Reviews', 'Photos' ] ) );
				nodes.push( el( 'p', 'ffgh-listing-check__fine', 'Position is an estimate from one search. What people see depends on where they are and what they type. Competitors are in the order Google returned them, without your own listing.' ) );
			} else {
				nodes.push( el( 'p', 'ffgh-listing-check__fine', 'We couldn\'t tell your category, so there\'s no comparison with businesses nearby.' ) );
			}

			var credits = ( ( data.business || {} ).credits || [] ).slice();
			( ( comparison || {} ).competitors || [] ).forEach( function ( competitor ) {
				( competitor.credits || [] ).forEach( function ( name ) {
					if ( -1 === credits.indexOf( name ) ) {
						credits.push( name );
					}
				} );
			} );
			nodes.push( credit( credits ) );

			show( nodes );
			markResult( true );

			state.check = { uuid: data.uuid, proof: data.proof };
			if ( report ) {
				report.hidden = false;
				message( report, '' );
			}
		}

		function showClosed( data ) {
			var nodes = business( data );
			var text = el( 'p', 'ffgh-listing-check__notice' );
			text.appendChild( document.createTextNode( 'Google shows this business as ' ) );
			text.appendChild( el( 'strong', '', 'temporarily' === data.closed ? 'temporarily closed' : 'permanently closed' ) );
			text.appendChild( document.createTextNode( '. If that\'s wrong, fix it first: customers are being told not to come.' ) );
			nodes.push( text, credit( ( data.business || {} ).credits ), contactButtons( root, data.contact ) );
			show( nodes );
			markResult( true );
		}

		function showMatches( data ) {
			var nodes = [];
			if ( 0 === data.matches.length ) {
				nodes.push( el( 'p', 'ffgh-listing-check__notice', 'Nothing else came up for that name and city. Try the full business name, or check the spelling.' ) );
				show( nodes );
				return;
			}

			nodes.push( el( 'h3', 'ffgh-listing-check__subheading', 'Is it one of these?' ) );
			var list = el( 'ul', 'ffgh-listing-check__matches' );
			data.matches.forEach( function ( match ) {
				var item = el( 'li' );
				var pick = el( 'button', 'ffgh-listing-check__match' );
				pick.setAttribute( 'type', 'button' );
				pick.appendChild( el( 'strong', '', match.name ) );
				if ( match.address ) {
					pick.appendChild( el( 'span', '', match.address ) );
				}
				pick.addEventListener( 'click', function () {
					if ( state.busy ) {
						return;
					}
					state.busy = true;
					post( endpoint + '/match', withCheck( data, { place_id: match.place_id } ) ).then( function ( answer ) {
						state.busy = false;
						handle( answer );
					} );
				} );
				item.appendChild( pick );
				list.appendChild( item );
			} );
			nodes.push( list, credit( data.credits ) );
			show( nodes );
		}

		function showError( answer ) {
			var code = answer.body && 'string' === typeof answer.body.error ? answer.body.error : 'busy';
			var text = MESSAGES[ code ] || MESSAGES.busy;
			var nodes = [ el( 'p', 'ffgh-listing-check__notice', text ) ];
			if ( 'busy' === code || ! MESSAGES[ code ] ) {
				nodes.push( contactButtons( root, answer.body.contact ) );
			}
			show( nodes );
		}

		function handle( answer ) {
			var data = answer.body && answer.body.data;
			hideReport();

			if ( 200 === answer.status && data && 'found' === data.status ) {
				showFound( data );
			} else if ( 200 === answer.status && data && 'closed' === data.status ) {
				showClosed( data );
			} else if ( 200 === answer.status && data && 'not_found' === data.status ) {
				show( [ el( 'p', 'ffgh-listing-check__notice', MESSAGES.not_found ), contactButtons( root, data.contact ) ] );
			} else {
				showError( answer );
			}

			track( root, 'listing_check_run', { result: data && data.status ? data.status : ( answer.body && answer.body.error ) || 'busy' } );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( state.busy ) {
				return;
			}

			var name = form.elements.name.value.trim();
			var city = form.elements.city.value.trim();
			if ( ! name || ! city ) {
				message( form, MESSAGES.invalid );
				( name ? form.elements.city : form.elements.name ).focus();
				return;
			}

			markResult( false );
			setBusy( form, true, true );

			function send( value ) {
				return post( endpoint, {
					name: name,
					city: city,
					turnstile_token: value,
					website: form.elements.website.value,
					page_url: pageUrl(),
				} );
			}

			freshToken().then( function ( value ) {
				if ( ! value ) {
					setBusy( form, false );
					message( form, MESSAGES.bot_check_failed );
					return null;
				}
				return send( value );
			} ).then( function ( answer ) {
				if ( ! shouldRetryBotCheck( answer, false ) ) {
					return answer;
				}
				// The token was expired or used: quietly get a new one and try once more.
				resetTurnstile();
				return waitForToken( Date.now() ).then( function ( value ) {
					return value ? send( value ) : answer;
				} );
			} ).then( function ( answer ) {
				if ( ! answer ) {
					return;
				}
				setBusy( form, false );
				resetTurnstile();
				handle( answer );
			} );
		} );

		if ( report ) {
			report.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				if ( state.busy || ! state.check ) {
					return;
				}

				var fields = report.elements;
				var email = fields.email.value.trim();
				if ( ! fields.name.value.trim() || ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) {
					message( report, MESSAGES.report_invalid );
					return;
				}

				setBusy( report, true, true );
				post( endpoint + '/report', withCheck( state.check, {
					name: fields.name.value.trim(),
					email: email,
					phone: fields.phone.value.trim(),
					// The SMS box is only on the form when the shortcode turns it on.
					sms_consent: fields.sms_consent && fields.sms_consent.checked ? '1' : '',
					consent_text: fields.consent_text ? fields.consent_text.value : '',
					sig: fields.sig ? fields.sig.value : '',
					website: fields.website.value,
					page_url: pageUrl(),
				} ) ).then( function ( answer ) {
					setBusy( report, false );
					if ( 200 === answer.status ) {
						report.hidden = true;
						if ( state.talk ) {
							state.talk.hidden = true;
						}
						if ( state.after ) {
							state.after.hidden = false;
						}
						if ( done ) {
							done.hidden = false;
							try {
								done.scrollIntoView( { behavior: 'smooth', block: 'center' } );
								done.focus( { preventScroll: true } );
							} catch ( e ) {
								done.focus();
							}
						}
						track( root, 'generate_lead', { form_name: FORM_NAME } );
					} else {
						message( report, reportMessage( answer ) );
					}
				} );
			} );
		}
	}

	function start() {
		var roots = document.querySelectorAll( '[data-ffgh-listing-check]' );
		for ( var i = 0; i < roots.length; i++ ) {
			try {
				init( roots[ i ] );
			} catch ( e ) {
				// Never break the page.
			}
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}( window, document ) );
