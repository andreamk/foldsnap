import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import FoldSnapTooltip from '../FoldSnapTooltip';

jest.mock( '@wordpress/components', () => ( {
	Popover: ( { children, onPointerEnter, onPointerLeave } ) => (
		<div
			onPointerEnter={ onPointerEnter }
			onPointerLeave={ onPointerLeave }
		>
			{ children }
		</div>
	),
} ) );

const renderTooltip = ( props = {} ) =>
	render(
		<FoldSnapTooltip
			content={ <strong>Formatted help</strong> }
			{ ...props }
		>
			<button>Folder</button>
		</FoldSnapTooltip>
	);

describe( 'FoldSnapTooltip', () => {
	let user;
	beforeEach( () => {
		jest.useFakeTimers();
		user = userEvent.setup( { advanceTimers: jest.advanceTimersByTime } );
	} );
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'delays opening, preserves formatted content and links the accessible description', async () => {
		renderTooltip();
		const trigger = screen.getByRole( 'button', { name: 'Folder' } );
		await user.hover( trigger );
		act( () => jest.advanceTimersByTime( 349 ) );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
		act( () => jest.advanceTimersByTime( 1 ) );
		const tooltip = screen.getByRole( 'tooltip' );
		expect( tooltip.querySelector( 'strong' ) ).toHaveTextContent(
			'Formatted help'
		);
		expect( trigger ).toHaveAttribute( 'aria-describedby', tooltip.id );
	} );

	it( 'cancels opening when the pointer leaves before the delay', async () => {
		renderTooltip();
		const trigger = screen.getByRole( 'button' );
		await user.hover( trigger );
		await user.unhover( trigger );
		act( () => jest.runOnlyPendingTimers() );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
	} );

	it( 'stays open while the pointer moves into its content and closes after leaving', async () => {
		renderTooltip();
		await user.hover( screen.getByRole( 'button' ) );
		act( () => jest.runOnlyPendingTimers() );
		await user.hover( screen.getByRole( 'tooltip' ) );
		act( () => jest.runOnlyPendingTimers() );
		expect( screen.getByRole( 'tooltip' ) ).toBeInTheDocument();
		await user.unhover( screen.getByRole( 'tooltip' ) );
		act( () => jest.runOnlyPendingTimers() );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
	} );

	it( 'opens from keyboard focus without moving focus and dismisses with Escape', async () => {
		renderTooltip();
		await user.tab();
		act( () => jest.runOnlyPendingTimers() );
		expect( screen.getByRole( 'tooltip' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button' ) ).toHaveFocus();
		await user.keyboard( '{Escape}' );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button' ) ).not.toHaveAttribute(
			'aria-describedby'
		);
	} );

	it( 'preserves the trigger action and closes on click', async () => {
		const onClick = jest.fn();
		render(
			<FoldSnapTooltip content="Help">
				<button onClick={ onClick }>Folder</button>
			</FoldSnapTooltip>
		);
		await user.hover( screen.getByRole( 'button' ) );
		act( () => jest.runOnlyPendingTimers() );
		await user.click( screen.getByRole( 'button' ) );
		act( () => jest.runOnlyPendingTimers() );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
	} );

	it( 'closes and cancels pending openings when disabled for a drag or dialog', async () => {
		const { rerender } = renderTooltip();
		await user.hover( screen.getByRole( 'button' ) );
		rerender(
			<FoldSnapTooltip content="Help" disabled>
				<button>Folder</button>
			</FoldSnapTooltip>
		);
		act( () => jest.runOnlyPendingTimers() );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
		await user.unhover( screen.getByRole( 'button' ) );
		await user.hover( screen.getByRole( 'button' ) );
		act( () => jest.runOnlyPendingTimers() );
		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
	} );
} );
