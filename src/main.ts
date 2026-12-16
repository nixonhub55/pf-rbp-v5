import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { HashRouter } from 'react-router-dom';
import 'bootstrap-icons/font/bootstrap-icons.css';
import './style.css';
import { App } from './app/App';

createRoot(document.getElementById('root')!).render(createElement(HashRouter, null, createElement(App)));
