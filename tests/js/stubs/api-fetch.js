/**
 * A stand-in for @wordpress/api-fetch in the Jest tests: every request goes
 * to the handler a test sets with `apiFetch.respond( ( request ) => … )`,
 * which returns the answer or throws the API's error, as the real package
 * resolves and rejects. Middleware given to `apiFetch.use()` is remembered,
 * not run.
 */
let handler = () => {
	throw new Error( 'No answer set for this request.' );
};

const apiFetch = jest.fn( ( request ) => {
	try {
		return Promise.resolve( handler( request ) );
	} catch ( error ) {
		return Promise.reject( error );
	}
} );

apiFetch.respond = ( next ) => {
	handler = next;
};

apiFetch.use = jest.fn();

module.exports = apiFetch;
module.exports.default = apiFetch;
