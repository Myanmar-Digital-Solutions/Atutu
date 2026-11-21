@if ($paginator->total() > 0)
    <nav class="pagination" aria-label="Pagination">
        <span class="page-total">
            Showing {{ number_format($paginator->firstItem()) }}–{{ number_format($paginator->lastItem()) }}
            of {{ number_format($paginator->total()) }}
        </span>

        @if ($paginator->onFirstPage())
            <span class="page-link is-disabled">Prev</span>
        @else
            <a class="page-link" href="{{ $paginator->previousPageUrl() }}" rel="prev">Prev</a>
        @endif

        <span class="page-info">Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>

        @if ($paginator->hasMorePages())
            <a class="page-link" href="{{ $paginator->nextPageUrl() }}" rel="next">Next</a>
        @else
            <span class="page-link is-disabled">Next</span>
        @endif
    </nav>
@endif
