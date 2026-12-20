/**
 * WordPress dependencies
 */
import {lazy} from '@wordpress/element';

/**
 * Internal dependencies
 */
const StripeGateway  = lazy( () => import( './stripe-gateway/gateway' ) );
const StripeFailed   = lazy(
	() =>
	import( './stripe-gateway/pages/failed-page' )
);
const SuccessPage     = lazy(
	() =>
	import( './stripe-gateway/pages/success-page' )
);
const StripeDashboard = lazy(
	() =>
	import( './stripe-gateway/pages/dashboard' )
);
const StripeWebhook   = lazy( () => import( './stripe-gateway/enable-webhook' ) );

const routerList = [
	{
		path: '/',
		render: () => < StripeDashboard / > ,
	},
	{
		path: '/gateways',
		render: () => < StripeGateway / > ,
	},
	{
		path: '/webhook',
		render: () => < StripeWebhook / > ,
	},
	{
		path: '/failed',
		render: () => < StripeFailed / > ,
	},
	{
		path: '/success',
		render: () => < SuccessPage / > ,
	},
	];
	export default routerList;
