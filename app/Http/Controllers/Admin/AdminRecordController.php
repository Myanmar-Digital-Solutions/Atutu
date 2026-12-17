<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\AdminRecordDetails;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminRecordController extends Controller
{
    use InteractsWithAdminPanel;

    /**
     * One record row, opened from any list that carries a data-record attribute.
     *
     * The same payload renders as a drawer fragment for the row click and as a
     * full page for a shared link, so both surfaces stay in step.
     */
    public function show(Request $request, string $record, int $id): View
    {
        $this->authorizeAdmin($request);

        $detail = AdminRecordDetails::show($record, $id);

        abort_if($detail === null, 404, 'This record is not available.');

        if ($request->boolean('fragment')) {
            return view('admin.records.partial', ['record' => $detail]);
        }

        return view('admin.records.show', ['record' => $detail]);
    }
}
