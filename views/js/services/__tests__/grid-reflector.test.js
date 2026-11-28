import { pollUntilGridReady } from '../grid-reflector';

describe( 'pollUntilGridReady', () => {
	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'stops without warning when the media collection becomes available', () => {
		const apply = jest
			.fn()
			.mockReturnValueOnce( false )
			.mockReturnValue( true );
		const onTimeout = jest.fn();

		pollUntilGridReady( apply, {
			maxAttempts: 3,
			interval: 10,
			onTimeout,
		} );
		jest.advanceTimersByTime( 30 );

		expect( apply ).toHaveBeenCalledTimes( 2 );
		expect( onTimeout ).not.toHaveBeenCalled();
	} );

	it( 'warns when the media collection never becomes available', () => {
		const apply = jest.fn( () => false );
		const onTimeout = jest.fn();

		pollUntilGridReady( apply, {
			maxAttempts: 2,
			interval: 10,
			onTimeout,
		} );
		jest.advanceTimersByTime( 30 );

		expect( apply ).toHaveBeenCalledTimes( 2 );
		expect( onTimeout ).toHaveBeenCalledTimes( 1 );
		expect( onTimeout.mock.calls[ 0 ][ 0 ] ).toContain(
			'could not find the active WordPress media collection'
		);
	} );
} );
