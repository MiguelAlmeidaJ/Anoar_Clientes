import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import Login from './pages/Login';
import Dashboard from './pages/Dashboard';
import Clients from './pages/Clients';
import './style.css';
const pages = {Login, Dashboard, Clients};
createInertiaApp({title: title => title + ' | ANOAR Clientes', resolve: name => {
    const page = pages[name as keyof typeof pages];
    if (!page) throw new Error('Página não encontrada');
    return page;
}, setup({el,App,props}){createRoot(el).render(<App {...props}/>);}});
