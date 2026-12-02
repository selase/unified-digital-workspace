<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HomeCare\Services\ClientImport;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Bringing existing clients in from a spreadsheet: upload, check every row, then confirm. */
final class ClientImportController extends Controller
{
    use ResolvesHomeCareTenant;

    private const KEEP_MINUTES = 30;

    public function index(Request $request): View
    {
        $this->allow($request, 'homecare.manage');

        return view('home-care::clients.import', ['preview' => null, 'token' => null, 'result' => session('import_result')]);
    }

    public function template(Request $request): Response
    {
        $this->allow($request, 'homecare.manage');

        return response(implode("\n", ClientImport::template())."\n", 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="home-care-clients-template.csv"']);
    }

    public function preview(Request $request, ClientImport $import): View|RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.manage');
        $request->validate(['file' => ['required', 'file', 'max:1024', 'mimes:csv,txt']], ['file.required' => 'Choose a CSV file.', 'file.max' => 'The file must be under 1 MB.', 'file.mimes' => 'The file must be a CSV (comma separated) file.']);

        $parsed = $import->parse((string) file_get_contents($request->file('file')->getRealPath()), $tenantId, (bool) $request->user()?->can('homecare.sensitive'));
        if ($parsed['problem'] !== null) {
            return back()->with('error', $parsed['problem']);
        }

        $token = Str::random(40);
        Cache::put($this->key($tenantId, $request, $token), $parsed['rows'], now()->addMinutes(self::KEEP_MINUTES));

        return view('home-care::clients.import', ['preview' => $parsed['rows'], 'token' => $token, 'result' => null]);
    }

    public function commit(Request $request, ClientImport $import): RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.manage');
        $rows = Cache::pull($this->key($tenantId, $request, (string) $request->input('token')));
        if (! is_array($rows)) {
            return redirect()->route('home-care.clients.import')->with('error', 'That check has expired. Upload the file again.');
        }

        return redirect()->route('home-care.clients.import')->with('import_result', $import->commit($tenantId, $rows, $this->actorId($request)));
    }

    private function key(string $tenantId, Request $request, string $token): string
    {
        return 'hc-client-import:'.$tenantId.':'.($request->user()?->id ?? 0).':'.$token;
    }
}
