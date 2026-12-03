@extends('layouts.app')
@section('title', 'Catálogo de Bolsas')

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h3 class="fw-bold mb-1">🛍️ Catálogo de Bolsas de Fábrica</h3>
        <p class="text-white-50 mb-0">Productos y medidas disponibles para pesaje y registro de producción</p>
    </div>
    <button class="btn btn-primary fw-bold" data-bs-toggle="modal" data-bs-target="#createProductModal">
        <i class="bi bi-plus-circle-fill me-1"></i> Registrar Nueva Bolsa
    </button>
</div>

<div class="card-custom">
    <!-- Barra de Búsqueda Inteligente y Filtros -->
    <div class="row g-2 align-items-center mb-3 pb-3 border-bottom border-secondary-subtle">
        <div class="col-12 col-lg-7">
            <div class="input-group">
                <span class="input-group-text bg-dark border-secondary text-white-50">
                    <i class="bi bi-search"></i>
                </span>
                <input
                    type="text"
                    id="searchProductsCatalog"
                    name="q"
                    class="form-control bg-dark border-secondary text-white"
                    value="{{ $search ?? '' }}"
                    autocomplete="off"
                    placeholder="Buscar por nombre, medida (ej. 10x22 o 1022), SKU, calibre o categoría..."
                    aria-label="Buscar bolsa en el catálogo"
                >
                <button
                    type="button"
                    id="clearProductsSearch"
                    class="btn btn-outline-secondary {{ empty($search) ? 'd-none' : '' }}"
                    title="Limpiar búsqueda"
                    aria-label="Limpiar búsqueda"
                >
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>
        </div>
        <div class="col-6 col-sm-5 col-lg-3">
            <select id="filterProductStatus" class="form-select bg-dark border-secondary text-white" aria-label="Filtrar por estado">
                <option value="all" {{ ($statusFilter ?? 'all') === 'all' ? 'selected' : '' }}>Todos los estados</option>
                <option value="active" {{ ($statusFilter ?? 'all') === 'active' ? 'selected' : '' }}>Solo Activos</option>
                <option value="inactive" {{ ($statusFilter ?? 'all') === 'inactive' ? 'selected' : '' }}>Solo Inactivos</option>
            </select>
        </div>
        <div class="col-6 col-sm-7 col-lg-2 text-end">
            <span id="productsSearchCounter" class="badge bg-dark border border-secondary text-white-50 px-3 py-2 fw-normal">
                Mostrando <strong id="visibleProductsCount" class="text-white">{{ $products->count() }}</strong> de {{ $products->count() }} bolsas
            </span>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-custom mb-0">
            <thead>
                <tr>
                    <th>Nombre de la Bolsa / Medida</th>
                    <th>Código / SKU</th>
                    <th>Costo Estimado</th>
                    <th>Precio Base</th>
                    <th>Estado</th>
                    <th class="text-end">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @foreach($products as $p)
                    @php
                        $searchParts = array_filter([
                            $p->name,
                            $p->sku,
                            $p->category,
                            $p->sale_unit,
                            $p->material_type,
                            ($p->width_inch && $p->length_inch) ? ((float) $p->width_inch . 'x' . (float) $p->length_inch) : null,
                            $p->gauge_caliber ? ('c-' . (float) $p->gauge_caliber . ' c' . (float) $p->gauge_caliber) : null,
                        ]);
                    @endphp
                    <tr
                        class="product-catalog-row"
                        data-status="{{ $p->is_active ? 'active' : 'inactive' }}"
                        data-search-text="{{ implode(' ', $searchParts) }}"
                    >
                        <td class="fw-bold text-white">{{ $p->name }}</td>
                        <td><span class="badge bg-secondary">{{ $p->sku }}</span></td>
                        <td>${{ number_format($p->cost, 2) }}</td>
                        <td class="text-success fw-bold">${{ number_format($p->price, 2) }}</td>
                        <td>
                            @if($p->is_active)
                                <span class="badge bg-success">Activo</span>
                            @else
                                <span class="badge bg-danger">Inactivo</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <button class="btn btn-outline-info btn-sm me-1" data-bs-toggle="modal" data-bs-target="#editProductModal{{ $p->id }}">
                                <i class="bi bi-pencil-square"></i>
                            </button>
                            <form action="{{ route('products.destroy', $p->id) }}" method="POST" class="d-inline" onsubmit="return confirm('¿Seguro que deseas eliminar este producto?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                <tr id="noProductsMatchRow" class="d-none">
                    <td colspan="6" class="text-center py-5 text-white-50">
                        <i class="bi bi-search fs-3 d-block mb-2 text-info"></i>
                        <span class="d-block mb-3">No se encontraron bolsas que coincidan con tu búsqueda.</span>
                        <button type="button" id="resetCatalogFiltersBtn" class="btn btn-outline-info btn-sm fw-bold">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Limpiar filtros
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

@foreach($products as $p)
    <!-- Edit Modal -->
    <div class="modal fade" id="editProductModal{{ $p->id }}" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('products.update', $p->id) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <div class="modal-header border-secondary-subtle">
                        <h5 class="modal-title fw-bold">Editar Bolsa</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label small text-white-50">Descripción / Nombre</label>
                            <input type="text" name="name" class="form-control" value="{{ $p->name }}" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small text-white-50">Código / SKU</label>
                            <input type="text" name="sku" class="form-control" value="{{ $p->sku }}" required>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col">
                                <label class="form-label small text-white-50">Costo ($)</label>
                                <input type="number" step="0.01" name="cost" class="form-control" value="{{ $p->cost }}" required>
                            </div>
                            <div class="col">
                                <label class="form-label small text-white-50">Precio ($)</label>
                                <input type="number" step="0.01" name="price" class="form-control" value="{{ $p->price }}" required>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-secondary-subtle">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-primary btn-sm fw-bold">Guardar Cambios</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endforeach

<!-- Create Modal -->
<div class="modal fade" id="createProductModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="{{ route('products.store') }}" method="POST">
                @csrf
                <div class="modal-header border-secondary-subtle">
                    <h5 class="modal-title fw-bold">Registrar Nueva Bolsa</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small text-white-50">Nombre / Medida de la Bolsa</label>
                        <input type="text" name="name" class="form-control" placeholder="Ej. Bolsa Negra 70x100 Pesada" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small text-white-50">Código / SKU</label>
                        <input type="text" name="sku" class="form-control" placeholder="Ej. BN-70100" required>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col">
                            <label class="form-label small text-white-50">Costo Estimado ($)</label>
                            <input type="number" step="0.01" name="cost" class="form-control" value="0.00" required>
                        </div>
                        <div class="col">
                            <label class="form-label small text-white-50">Precio Base ($)</label>
                            <input type="number" step="0.01" name="price" class="form-control" value="0.00" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-secondary-subtle">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-bold">Registrar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const searchInput = document.getElementById('searchProductsCatalog');
    const clearBtn = document.getElementById('clearProductsSearch');
    const statusSelect = document.getElementById('filterProductStatus');
    const visibleCountEl = document.getElementById('visibleProductsCount');
    const noMatchRow = document.getElementById('noProductsMatchRow');
    const resetBtn = document.getElementById('resetCatalogFiltersBtn');

    if (!searchInput || !statusSelect) return;

    function normalizeSearchText(str) {
        return (str || '')
            .toString()
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '');
    }

    const precomputedRows = Array.from(document.querySelectorAll('.product-catalog-row')).map(function (row) {
        const norm = normalizeSearchText(row.dataset.searchText || '');
        return {
            el: row,
            status: row.dataset.status || 'active',
            norm: norm,
            alnum: norm.replace(/[^0-9a-z]/g, ''),
            digits: norm.replace(/[^0-9]/g, ''),
            dim: norm.replace(/(\d+)\s*[x\*]\s*(\d+)/g, '$1$2 $1x$2'),
        };
    });

    function matchSmartSearch(item, query) {
        const qNorm = normalizeSearchText(query.trim());
        if (!qNorm) return true;

        const tokens = qNorm.split(/\s+/).filter(Boolean);
        return tokens.every(function (token) {
            if (item.norm.includes(token) || item.dim.includes(token)) {
                return true;
            }
            const cleanToken = token.replace(/[^0-9a-z]/g, '');
            if (cleanToken.length > 1 && item.alnum.includes(cleanToken)) {
                return true;
            }
            const numericToken = token.replace(/[^0-9]/g, '');
            if (numericToken.length >= 3 && item.digits.includes(numericToken)) {
                return true;
            }
            return false;
        });
    }

    function filterCatalogRows() {
        const query = searchInput.value || '';
        const selectedStatus = statusSelect.value || 'all';
        let visibleCount = 0;

        if (clearBtn) {
            clearBtn.classList.toggle('d-none', query.trim() === '');
        }

        precomputedRows.forEach(function (item) {
            const matchesStatus = selectedStatus === 'all' || item.status === selectedStatus;
            const matchesText = matchSmartSearch(item, query);
            const show = matchesStatus && matchesText;
            item.el.classList.toggle('d-none', !show);
            if (show) visibleCount++;
        });

        if (visibleCountEl) {
            visibleCountEl.textContent = visibleCount;
        }
        if (noMatchRow) {
            noMatchRow.classList.toggle('d-none', visibleCount > 0 || precomputedRows.length === 0);
        }
    }

    function resetFilters() {
        searchInput.value = '';
        statusSelect.value = 'all';
        filterCatalogRows();
        searchInput.focus();
    }

    searchInput.addEventListener('input', filterCatalogRows);
    searchInput.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && searchInput.value !== '') {
            searchInput.value = '';
            filterCatalogRows();
        }
    });
    statusSelect.addEventListener('change', filterCatalogRows);
    if (clearBtn) clearBtn.addEventListener('click', function () {
        searchInput.value = '';
        filterCatalogRows();
        searchInput.focus();
    });
    if (resetBtn) resetBtn.addEventListener('click', resetFilters);

    filterCatalogRows();
});
</script>
@endsection
