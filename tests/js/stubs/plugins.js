/**
 * A stand-in for @wordpress/plugins in the Jest tests: registering a
 * plugin only records the call.
 */
module.exports = { registerPlugin: jest.fn() };
