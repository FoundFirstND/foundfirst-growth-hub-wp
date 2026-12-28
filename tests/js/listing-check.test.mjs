// Tests for assets/listing-check.js's link and text helpers. Zero dependencies: node --test tests/js/

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SOURCE = readFileSync( new URL( '../../assets/listing-check.js', import.meta.url ), 'utf8' );

function load() {
	const window = {};
	const document = { readyState: 'complete', querySelectorAll: () => [] };
	window.window = window;
	vm.runInNewContext( SOURCE, { window, document } );
	return window.ffghListingCheck;
}

const helpers = load();

test( 'ordinals for the search position', () => {
	assert.deepEqual( [ 1, 2, 3, 4, 8, 11, 12, 13, 21, 22, 103 ].map( helpers.ordinal ), [ '1st', '2nd', '3rd', '4th', '8th', '11th', '12th', '13th', '21st', '22nd', '103rd' ] );
} );

test( 'the number under the Text me button', () => {
	assert.equal( helpers.formatPhone( '+17015990187' ), '701-599-0187' );
} );

test( 'the text link carries the number and the filled-in message, encoded', () => {
	assert.equal(
		helpers.smsHref( '+17015990187', 'Hi, I ran the check for A&B Plumbing and scored 72/100.' ),
		'sms:+17015990187?&body=Hi%2C%20I%20ran%20the%20check%20for%20A%26B%20Plumbing%20and%20scored%2072%2F100.'
	);
} );

test( 'a link is only ever a phone number or an email address', () => {
	assert.equal( helpers.smsHref( 'javascript:alert(1)', 'x' ), '' );
	assert.equal( helpers.mailtoHref( 'javascript:alert(1)//@x.com', 'x' ), '' );
	assert.equal( helpers.mailtoHref( 'a@b.co?cc=evil@x.com', 'x' ), '' );
	assert.equal( helpers.mailtoHref( 'info@foundfirst.us', 'Google Profile Check: A (72/100)' ), 'mailto:info@foundfirst.us?subject=Google%20Profile%20Check%3A%20A%20(72%2F100)' );
} );

test( 'the shortcode\'s number and email win over Growth Hub\'s', () => {
	const root = { getAttribute: ( name ) => ( { 'data-text-number': '+17015550100', 'data-email': '' } )[ name ] };
	const contact = helpers.contactFor( root, { text_number: '+17015990187', email: 'info@foundfirst.us', text_body: 'Hi', email_subject: 'Subject' } );

	assert.equal( contact.text_number, '+17015550100' );
	assert.equal( contact.email, 'info@foundfirst.us' );
	assert.equal( contact.text_body, 'Hi' );
} );

// A tiny DOM for the contact line: elements with children, text and attributes.
function fakeDocument() {
	const text = ( value ) => ( { nodeType: 3, textContent: String( value ) } );
	const element = ( tag ) => ( {
		tagName: tag.toUpperCase(),
		className: '',
		textContent: '',
		children: [],
		attributes: {},
		listeners: {},
		appendChild( child ) {
			this.children.push( child );
			return child;
		},
		setAttribute( name, value ) {
			this.attributes[ name ] = String( value );
		},
		addEventListener( name, handler ) {
			this.listeners[ name ] = handler;
		},
	} );
	return { readyState: 'complete', querySelectorAll: () => [], createElement: element, createTextNode: text, body: null };
}

function loadWithDom() {
	const window = {};
	const document = fakeDocument();
	window.window = window;
	vm.runInNewContext( SOURCE, { window, document } );
	return window.ffghListingCheck;
}

function words( node ) {
	return node.textContent + node.children.map( ( child ) => ( child.children ? words( child ) : child.textContent ) ).join( '' );
}

const root = ( attributes ) => ( { getAttribute: ( name ) => attributes[ name ] || '' } );
const CONTACT = { text_number: '+17015990187', email: 'info@foundfirst.us', text_body: 'Hi', email_subject: 'Check' };

test( 'one small line under the report form, with both links', () => {
	const line = loadWithDom().contactLine( root( {} ), CONTACT );
	const links = line.children.filter( ( child ) => 'A' === child.tagName );

	assert.equal( words( line ), 'Rather talk it through? Text us or email us' );
	assert.deepEqual( links.map( ( link ) => link.attributes.href ), [ 'sms:+17015990187?&body=Hi', 'mailto:info@foundfirst.us?subject=Check' ] );
} );

test( 'with only an email, the line reads "Email us"', () => {
	const line = loadWithDom().contactLine( root( {} ), { email: 'info@foundfirst.us' } );

	assert.equal( words( line ), 'Rather talk it through? Email us' );
} );

test( 'with no number or email, there is no line', () => {
	assert.equal( loadWithDom().contactLine( root( {} ), {} ), null );
} );

test( 'a token is sent only while fresh: under 4 minutes, not expired, tab not hidden since', () => {
	const issued = 1_000_000;
	assert.equal( helpers.tokenIsFresh( issued, 0, issued + 60_000, false ), true );
	assert.equal( helpers.tokenIsFresh( issued, 0, issued + 240_000, false ), false );
	assert.equal( helpers.tokenIsFresh( issued, 0, issued + 1_000, true ), false );
	assert.equal( helpers.tokenIsFresh( 0, 0, issued, false ), false );
	assert.equal( helpers.tokenIsFresh( issued, issued + 5_000, issued + 10_000, false ), false );
	assert.equal( helpers.tokenIsFresh( issued, issued - 5_000, issued + 10_000, false ), true );
} );

test( 'one quiet retry, only when Cloudflare said the token was stale', () => {
	const stale = { status: 422, body: { error: 'bot_check_failed', reason: 'stale' } };
	assert.equal( helpers.shouldRetryBotCheck( stale, false ), true );
	assert.equal( helpers.shouldRetryBotCheck( stale, true ), false );
	assert.equal( helpers.shouldRetryBotCheck( { status: 422, body: { error: 'bot_check_failed' } }, false ), false );
	assert.equal( helpers.shouldRetryBotCheck( { status: 503, body: { error: 'busy' } }, false ), false );
	assert.equal( helpers.shouldRetryBotCheck( null, false ), false );
} );

test( 'follow-up requests carry the check and its proof', () => {
	const data = { uuid: 'u1', proof: '123.abc', score: 72 };
	assert.deepEqual( { ...helpers.withCheck( data ) }, { uuid: 'u1', proof: '123.abc' } );
	assert.deepEqual( { ...helpers.withCheck( data, { place_id: 'p' } ) }, { uuid: 'u1', proof: '123.abc', place_id: 'p' } );
} );

test( 'the message when a report did not go through', () => {
	assert.match( helpers.reportMessage( { status: 403, body: { error: 'expired' } } ), /timed out/ );
	assert.match( helpers.reportMessage( { status: 429, body: { error: 'too_many_reports' } } ), /in an hour/ );
	assert.match( helpers.reportMessage( { status: 422, body: { error: 'invalid' } } ), /valid email/ );
	assert.match( helpers.reportMessage( { status: 503, body: { error: 'busy' } } ), /try again in a minute/ );
	assert.match( helpers.reportMessage( { status: 0, body: {} } ), /try again in a minute/ );
} );
