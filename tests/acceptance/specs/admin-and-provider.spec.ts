import { drainUntilJudged, itemState, php } from '../support/wp';
import { ON_TOPIC_COMMENT, ON_TOPIC_REPLY, PROVIDER_OFF_TOPIC_BODY, SEEDED_TOPIC_BODY } from '../support/state';
import { expect, findPost, forumContent, listRow, permalink, ref, seedComment, seedReply, seedTopic, tagged, test } from '../support/fixtures';

const SEEDED = 'on-topic 0.97 · spam 0.01 · abuse 0.00 → approved';

test.describe( 'Admin visibility', () => {
	test( 'AC-09 the Jev column shows the decision on Comments, Topics, and Replies', async ( { as, suite } ) => {
		const r = ref();
		const title = `Column check for hook priorities (${ r })`;
		const comment = tagged( 'Column check: priority 5 runs before the default 10.', r );
		seedComment( suite.postId, suite.users.subscriber.id, comment, true );
		const topic = seedTopic( suite.forumId, suite.users.subscriber.id, title, tagged( SEEDED_TOPIC_BODY, r ), true );
		seedReply( suite.forumId, topic, suite.users.subscriber.id, `Reply To: ${ title }`, tagged( ON_TOPIC_REPLY, r ), true );

		const admin = await as( 'admin' );
		const screens: Array<[ string, string ]> = [
			[ `wp-admin/edit-comments.php?p=${ suite.postId }`, comment ],
			[ `wp-admin/edit.php?post_type=topic&s=${ encodeURIComponent( title ) }`, title ],
			// Reply titles can be empty, so replies are found by the topic shown in their row.
			[ `wp-admin/edit.php?post_type=reply&bbp_forum_id=${ suite.forumId }&orderby=date&order=desc`, title ],
		];
		for ( const [ url, text ] of screens ) {
			await admin.goto( url );
			await expect( admin.getByRole( 'columnheader', { name: 'Jev' } ).first() ).toBeVisible();
			await expect( listRow( admin, text ) ).toContainText( SEEDED );
		}
	} );
} );

test.describe( 'Provider not configured', () => {
	test( 'AC-10 a topic is published immediately and never queued', async ( { as, suite } ) => {
		const r = ref();
		const title = `Is add_action order guaranteed? (${ r })`;
		const page = await as( 'subscriber', { providerOff: true } );
		await page.goto( permalink( suite.forumId ) );
		await page.getByRole( 'textbox', { name: /Topic Title/ } ).fill( title );
		await forumContent( page, 'topic' ).fill( tagged( PROVIDER_OFF_TOPIC_BODY, r ) );
		await page.getByRole( 'button', { name: 'Submit' } ).click();

		await expect( page.getByRole( 'heading', { name: title } ) ).toBeVisible();
		await expect( page.getByText( 'Your topic is pending moderation.' ) ).toHaveCount( 0 );
		const id = findPost( 'topic', suite.users.subscriber.id, title );
		expect( itemState( 'topic', id ) ).toEqual( { status: 'publish', queued: false, jev: null } );
	} );
} );

const FAILED = 'Jev failed after 3 attempts';

/** Turn a seeded item into one Jev gave up on: held, retries used up, no result, base approve. */
function failItem( type: 'comment' | 'reply', id: number ): void {
	php( `
		$item = [ 'type' => '${ type }', 'id' => ${ id } ];
		if ( 'comment' === $item['type'] ) {
			wp_set_comment_status( ${ id }, 'hold' );
		} else {
			bbp_unapprove_reply( ${ id } );
		}
		delete_item_meta( $item, META_KEY );
		delete_item_meta( $item, PENDING_META );
		update_item_meta( $item, ATTEMPTS_META, MAX_ATTEMPTS );
		update_item_meta( $item, BASE_META, '1' );
		return true;
	` );
}

test.describe( 'Jev failures', () => {
	test( 'AC-12 a moderator retries a comment Jev failed on, and it is triaged', async ( { as, suite } ) => {
		const r = ref();
		const id = seedComment( suite.postId, suite.users.subscriber.id, tagged( ON_TOPIC_COMMENT, r ) );
		failItem( 'comment', id );

		const admin = await as( 'admin' );
		await admin.goto( `wp-admin/edit-comments.php?comment_status=moderated&p=${ suite.postId }` );
		const row = listRow( admin, r );
		await expect( row ).toContainText( FAILED );
		await row.hover();
		await row.getByRole( 'link', { name: 'Retry Jev' } ).click();

		await expect( admin.getByText( '1 item queued for Jev.' ) ).toBeVisible();
		expect( itemState( 'comment', id ) ).toMatchObject( { status: 'unapproved', queued: true } );
		// Jev's live decision varies; the retry is proven once a result is stored.
		expect( drainUntilJudged( 'comment', id ) ).toMatchObject( { queued: false, jev: expect.stringMatching( / → / ) } );
	} );

	test( 'AC-12 Retry Jev as a bulk action queues failed replies', async ( { as, suite } ) => {
		const r = ref();
		const title = `Bulk retry for failed replies (${ r })`;
		const topic = seedTopic( suite.forumId, suite.users.subscriber.id, title, tagged( SEEDED_TOPIC_BODY, r ), true );
		const reply = seedReply( suite.forumId, topic, suite.users.subscriber.id, `Reply To: ${ title }`, tagged( ON_TOPIC_REPLY, r ) );
		failItem( 'reply', reply );

		const admin = await as( 'admin' );
		await admin.goto( `wp-admin/edit.php?post_type=reply&post_status=pending&bbp_forum_id=${ suite.forumId }&orderby=date&order=desc` );
		const row = listRow( admin, title );
		await expect( row ).toContainText( FAILED );
		await row.getByRole( 'checkbox' ).check();
		await admin.locator( '#bulk-action-selector-top' ).selectOption( 'jct_retry' );
		await admin.locator( '#doaction' ).click();

		await expect( admin.getByText( '1 item queued for Jev.' ) ).toBeVisible();
		expect( itemState( 'reply', reply ) ).toMatchObject( { status: 'pending', queued: true } );
		expect( drainUntilJudged( 'reply', reply ) ).toMatchObject( { queued: false, jev: expect.stringMatching( / → / ) } );
	} );

	test( 'AC-12 Retry Jev is hidden while the provider is not configured', async ( { as, suite } ) => {
		const r = ref();
		const id = seedComment( suite.postId, suite.users.subscriber.id, tagged( ON_TOPIC_COMMENT, r ) );
		failItem( 'comment', id );

		const admin = await as( 'admin', { providerOff: true } );
		await admin.goto( `wp-admin/edit-comments.php?comment_status=moderated&p=${ suite.postId }` );
		const row = listRow( admin, r );
		await expect( row ).toContainText( FAILED );
		await expect( row.getByRole( 'link', { name: 'Retry Jev', includeHidden: true } ) ).toHaveCount( 0 );
		await expect( admin.locator( '#bulk-action-selector-top option[value="jct_retry"]' ) ).toHaveCount( 0 );

		// Leave nothing failed behind for later runs.
		php( `wp_delete_comment( ${ id }, true ); return true;` );
	} );
} );
