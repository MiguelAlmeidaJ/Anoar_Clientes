import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import Welcome from './pages/Welcome';
import './style.css';
createInertiaApp({resolve: name => {if(name !== 'Welcome') throw new Error('Página não encontrada'); return Welcome;},setup({el,App,props}){createRoot(el).render(<App {...props}/>);}});
