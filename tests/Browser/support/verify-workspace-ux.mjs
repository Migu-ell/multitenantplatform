import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installWorkspaceUx } from '../../../resources/js/workspace-ux.js';

class Element {
    dataset = {};
    attributes = new Map();
    children = [];
    setAttribute(name, value) { this.attributes.set(name, value); }
    removeAttribute(name) { this.attributes.delete(name); }
    hasAttribute(name) { return this.attributes.has(name); }
    append(element) { element.parent = this; this.children.push(element); }
    remove() { this.parent.children = this.parent.children.filter(child => child !== this); }
    querySelectorAll() { return []; }
    querySelector(selector) { return selector === '[data-submission-status]' ? this.children.find(child => child.dataset.submissionStatus) : null; }
}

class Form extends Element {
    method = 'post';
    target = '';
}

const documentTarget = new EventTarget();
documentTarget.documentElement = new Element();
documentTarget.body = new Element();
documentTarget.querySelectorAll = () => [];
documentTarget.createElement = () => new Element();
Object.assign(globalThis, {
    document: documentTarget,
    window: new EventTarget(),
    HTMLFormElement: Form,
    MutationObserver: class { observe() {} },
    requestAnimationFrame: callback => { callback(); return 1; },
});
installWorkspaceUx();
installWorkspaceUx();

async function submit(form, { prevented = false, submitter = new Element() } = {}) {
    const event = new Event('submit', { cancelable: true });
    Object.defineProperties(event, { target: { value: form }, submitter: { value: submitter } });
    if (prevented) event.preventDefault();
    document.dispatchEvent(event);
    await Promise.resolve();
    return event;
}

test('native writes show one pending status and reject repeat submits without disabling payload controls', async () => {
    const form = new Form();
    const button = new Element();
    assert.equal((await submit(form, { submitter: button })).defaultPrevented, false);
    assert.equal(form.dataset.submitting, 'true');
    assert.equal(button.attributes.get('aria-busy'), 'true');
    assert.equal(button.hasAttribute('disabled'), false);
    assert.equal(form.children.length, 1);
    assert.equal((await submit(form)).defaultPrevented, true);
    assert.equal(form.children.length, 1);
});

test('AJAX, offline and confirmation-prevented submissions are untouched', async () => {
    const form = new Form();
    await submit(form, { prevented: true });
    assert.equal(form.dataset.submitting, undefined);
    assert.equal(form.children.length, 0);
    const managed = new Form();
    managed.setAttribute('data-managed-submission', '');
    await submit(managed);
    assert.equal(managed.dataset.submitting, undefined);
});

test('GET filters and new-window forms stay usable', async () => {
    const search = new Form();
    search.method = 'get';
    const newWindow = new Form();
    newWindow.target = '_blank';
    await submit(search);
    await submit(newWindow);
    assert.equal(search.dataset.submitting, undefined);
    assert.equal(newWindow.dataset.submitting, undefined);
});

test('a later submit handler can still take ownership before pending state is applied', async () => {
    const form = new Form();
    document.addEventListener('submit', event => event.preventDefault(), { once: true });
    await submit(form);
    assert.equal(form.dataset.submitting, undefined);
});

test('returning through browser history clears pending state and allows retry', async () => {
    const form = new Form();
    await submit(form);
    window.dispatchEvent(new Event('pageshow'));
    assert.equal(form.dataset.submitting, undefined);
    assert.equal(form.hasAttribute('aria-busy'), false);
    assert.equal(form.children.length, 0);
    assert.equal((await submit(form)).defaultPrevented, false);
});
