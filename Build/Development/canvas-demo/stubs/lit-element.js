/**
 * Demo only: the little of lit-element that GridViewActions.js needs: a
 * custom element that keeps its children and calls firstUpdated() once.
 */
export class LitElement extends HTMLElement {
    connectedCallback() {
        if (this.shadowRoot) {
            return;
        }
        this.attachShadow({ mode: 'open' }).innerHTML = '<slot></slot>';
        queueMicrotask(() => this.firstUpdated?.());
    }
}

export const html = (strings, ...values) => String.raw({ raw: strings }, ...values);
