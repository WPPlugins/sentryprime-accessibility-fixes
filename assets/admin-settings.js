( function () {
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-afe-copy-target]' );
		if ( ! button ) {
			return;
		}
		var targetId = button.getAttribute( 'data-afe-copy-target' );
		var element = targetId ? document.getElementById( targetId ) : null;
		if ( ! element || ! navigator.clipboard ) {
			return;
		}
		navigator.clipboard.writeText( element.textContent.trim() );
	} );

	document.addEventListener( 'change', function ( event ) {
		var select = event.target;
		if ( ! select || ! select.classList || ! select.classList.contains( 'afe-auto-submit' ) ) {
			return;
		}
		if ( select.form ) {
			select.form.submit();
		}
	} );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.getAttribute ) {
			return;
		}
		var message = form.getAttribute( 'data-afe-confirm' );
		if ( ! message ) {
			return;
		}
		if ( ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );
}() );
