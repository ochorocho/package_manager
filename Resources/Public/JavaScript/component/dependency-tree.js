import { html, LitElement, nothing } from 'lit';
import '@typo3/backend/element/icon-element.js';
import labels from '~labels/package_manager.module';
import { fetchDependencyTree } from '@ochorocho/package-manager/api/composer-api.js';
import { resolveErrorMessage } from '@ochorocho/package-manager/util/ajax-error.js';
import { EVENTS } from '@ochorocho/package-manager/util/constants.js';
import { renderError, renderLoading } from '@ochorocho/package-manager/util/view-states.js';

/**
 * `<typo3-package-manager-dependency-tree>`
 *
 * Recursive expandable tree of installed packages and their composer
 * dependencies. Owns its own expansion state — collapsing, level-1 expand,
 * full expand and per-node toggle. Loads the tree on connect.
 */
export class DependencyTreePanel extends LitElement {
    static properties = {
        tree: { type: Object, state: true },
        loading: { type: Boolean, state: true },
        error: { type: String, state: true },
        expandedNodes: { type: Object, state: true },
        activeNode: { type: String, state: true },
    };

    constructor() {
        super();
        this.tree = null;
        this.loading = false;
        this.error = null;
        this._onOperationCompleted = () => this.refresh();
        this.expandedNodes = new Set();
        this.activeNode = null;
    }

    get packages() {
        return this.tree?.installed ?? [];
    }

    createRenderRoot() {
        return this;
    }

    connectedCallback() {
        super.connectedCallback();
        document.addEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
        this.refresh();
    }

    disconnectedCallback() {
        super.disconnectedCallback();
        document.removeEventListener(EVENTS.OPERATION_COMPLETED, this._onOperationCompleted);
    }

    async refresh() {
        this.loading = true;
        this.error = null;
        try {
            this.tree = (await fetchDependencyTree()).tree;
        } catch (error) {
            console.error(error);
            this.error = await resolveErrorMessage(error);
        } finally {
            this.loading = false;
        }
    }

    toggleNode(nodeKey) {
        const next = new Set(this.expandedNodes);
        if (next.has(nodeKey)) {
            next.delete(nodeKey);
        } else {
            next.add(nodeKey);
        }
        this.expandedNodes = next;
    }

    expandFirstLevel() {
        const next = new Set();
        for (const pkg of this.packages) {
            if (pkg.requires && pkg.requires.length > 0) {
                next.add(pkg.name);
            }
        }
        this.expandedNodes = next;
    }

    expandAll() {
        const next = new Set();
        const collect = (packages, parentKey = '') => {
            if (!packages) {
                return;
            }
            for (const pkg of packages) {
                const nodeKey = parentKey ? `${parentKey}>${pkg.name}` : pkg.name;
                if (pkg.requires && pkg.requires.length > 0) {
                    next.add(nodeKey);
                    collect(pkg.requires, nodeKey);
                }
            }
        };
        collect(this.packages);
        this.expandedNodes = next;
    }

    collapseAll() {
        this.expandedNodes = new Set();
    }

    render() {
        if (this.error !== null) {
            return renderError({ message: labels.get('dependencyTree.load.error'), detail: this.error, retry: () => this.refresh() });
        }
        if (!this.tree) {
            return renderLoading(labels.get('dependencyTree.loading'));
        }

        return html`
            <div>
                <div class="card">
                    <div class="card-header">
                        <div class="card-icon">
                            <typo3-backend-icon identifier="apps-pagetree-root" size="small"></typo3-backend-icon>
                        </div>
                        <div class="card-header-body">
                            <h2 class="card-title">${labels.get('dependencyTree.title')}</h2>
                            <span class="card-subtitle">${labels.get('dependencyTree.subtitle', [this.packages.length])}</span>
                        </div>
                        <div class="card-header-actions">
                            <div class="btn-group" role="group">
                                <button type="button" class="btn btn-default btn-sm"
                                    @click=${() => this.expandAll()}
                                    title="${labels.get('dependencyTree.expandAll.title')}">
                                    <typo3-backend-icon identifier="actions-plus" size="small"></typo3-backend-icon>
                                    ${labels.get('dependencyTree.expandAll')}
                                </button>
                                <button type="button" class="btn btn-default btn-sm"
                                    @click=${() => this.expandFirstLevel()}
                                    title="${labels.get('dependencyTree.level1.title')}">
                                    <typo3-backend-icon identifier="actions-caret-down" size="small"></typo3-backend-icon>
                                    ${labels.get('dependencyTree.level1')}
                                </button>
                                <button type="button" class="btn btn-default btn-sm"
                                    @click=${() => this.collapseAll()}
                                    title="${labels.get('dependencyTree.collapse.title')}">
                                    <typo3-backend-icon identifier="actions-minus" size="small"></typo3-backend-icon>
                                    ${labels.get('dependencyTree.collapse')}
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="card-body pm-scroll-600">
                        <div class="dependency-tree" role="tree" aria-label="${labels.get('dependencyTree.ariaLabel')}"
                            @keydown=${(e) => this.handleKeydown(e)}>
                            ${this.packages.map((pkg) => this.renderTreeNode(pkg, 1))}
                        </div>
                    </div>
                </div>
            </div>
        `;
    }

    /**
     * Keys of the ARIA tree pattern. Only the active node is in the tab order.
     */
    handleKeydown(event) {
        const current = event.target.closest('[role="treeitem"]');
        if (!current) {
            return;
        }
        const visible = Array.from(this.querySelectorAll('[role="treeitem"]'));
        const index = visible.indexOf(current);
        const expanded = current.getAttribute('aria-expanded');
        let target = null;

        switch (event.key) {
            case 'ArrowDown':
                target = visible[index + 1];
                break;
            case 'ArrowUp':
                target = visible[index - 1];
                break;
            case 'Home':
                target = visible[0];
                break;
            case 'End':
                target = visible[visible.length - 1];
                break;
            case 'ArrowRight':
                if (expanded === 'false') {
                    this.toggleNode(current.dataset.key);
                } else if (expanded === 'true') {
                    target = visible[index + 1];
                }
                break;
            case 'ArrowLeft':
                if (expanded === 'true') {
                    this.toggleNode(current.dataset.key);
                } else {
                    target = current.parentElement.closest('[role="treeitem"]');
                }
                break;
            case 'Enter':
            case ' ':
                if (expanded !== null) {
                    this.toggleNode(current.dataset.key);
                }
                break;
            default:
                return;
        }
        event.preventDefault();
        if (target) {
            this.activeNode = target.dataset.key;
            target.focus();
        }
    }

    renderTreeNode(pkg, level, parentKey = '') {
        const nodeKey = parentKey ? `${parentKey}>${pkg.name}` : pkg.name;
        const childCount = pkg.requires?.length ?? 0;
        const hasChildren = childCount > 0;
        const isExpanded = hasChildren && this.expandedNodes.has(nodeKey);
        // Falls back to the first node, also if the active one was collapsed away.
        const activeKey = this.isVisible(this.activeNode) ? this.activeNode : this.packages[0].name;

        return html`
            <div class="pm-tree-node" role="treeitem" data-key="${nodeKey}"
                aria-labelledby="pm-tree-row-${nodeKey}"
                aria-level="${level}"
                aria-expanded=${hasChildren ? String(isExpanded) : nothing}
                tabindex="${nodeKey === activeKey ? '0' : '-1'}">
                <div class="pm-tree-row ${hasChildren ? 'cursor-pointer' : ''}" id="pm-tree-row-${nodeKey}"
                    @click=${() => this.handleClick(nodeKey, hasChildren)}>
                    ${hasChildren ? html`
                        <typo3-backend-icon
                            identifier="${isExpanded ? 'actions-caret-down' : 'actions-caret-right'}"
                            size="small"></typo3-backend-icon>
                    ` : html`<span class="pm-tree-spacer" aria-hidden="true"></span>`}
                    <strong>${pkg.name}</strong>
                    <span class="badge badge-default">${pkg.version ?? ''}</span>
                    ${hasChildren && !isExpanded ? html`
                        <span class="badge badge-info">${labels.get(
                            childCount === 1 ? 'dependencyTree.deps.one' : 'dependencyTree.deps.other',
                            [childCount],
                        )}</span>
                    ` : nothing}
                    ${pkg.description ? html`<small>${pkg.description}</small>` : nothing}
                </div>
                ${isExpanded ? html`
                    <div class="pm-tree-group" role="group">
                        ${pkg.requires.map((child) => this.renderTreeNode(child, level + 1, nodeKey))}
                    </div>
                ` : nothing}
            </div>
        `;
    }

    /**
     * A node is visible if all its parents are expanded.
     */
    isVisible(nodeKey) {
        if (nodeKey === null) {
            return false;
        }
        const names = nodeKey.split('>');
        return this.packages.some((pkg) => pkg.name === names[0])
            && names.slice(1).every((_name, i) => this.expandedNodes.has(names.slice(0, i + 1).join('>')));
    }

    handleClick(nodeKey, hasChildren) {
        this.activeNode = nodeKey;
        if (hasChildren) {
            this.toggleNode(nodeKey);
        }
    }
}

customElements.define('typo3-package-manager-dependency-tree', DependencyTreePanel);
