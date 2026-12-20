/**
 * External dependencies
 */
import {Suspense} from '@wordpress/element';
import {Provider} from 'react-redux';
import {Route, Routes} from 'react-router-dom';

/**
 * Internal dependencies
 */
import store from './store';
import ErrorBoundary from './utils/error-boundary';
import './assets/css/global.scss';
import BWFHeaderMenu from './components/bwf-header-menu';
import routesList from './routes';

const App = () => {
    return (
        <>
            <Provider store={store}>
                <BWFHeaderMenu/>
                <div className="stripe-wrap">
                    <ErrorBoundary>
                        <Suspense fallback={<></>}>
                            <Routes>
                                {routesList.map((route) => (
                                    <Route
                                        key={route.path}
                                        path={route.path}
                                        element={route.render()}
                                    />
                                ))}
                                <Route path="*" element={routesList[0].render()}/>
                            </Routes>
                        </Suspense>
                    </ErrorBoundary>
                </div>
            </Provider>
        </>
    );
};
export default App;
