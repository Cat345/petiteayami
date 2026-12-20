/**
 * External dependencies
 */
import {unstable_HistoryRouter as HistoryRouter} from 'react-router-dom';
/**
 * WordPress dependencies
 */
import {render} from '@wordpress/element';

/**
 * Internal dependencies
 */
import App from './app';
import {getHistory} from './utils/navigation';
import {setPublicPath} from './utils';

setPublicPath();

render(
	< HistoryRouter history = {getHistory()} >
		< App / >
	< / HistoryRouter > ,
	document.getElementById( 'bwfsg-page' )
);
