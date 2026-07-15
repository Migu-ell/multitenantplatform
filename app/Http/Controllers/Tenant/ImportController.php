<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Imports\ImportProductsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ImportProductsRequest;
use App\Models\Product;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ImportController extends Controller
{
    public function form()
    {
        Gate::authorize('import', Product::class);

        return view('app.products.import');
    }

    public function import(ImportProductsRequest $request, ImportProductsAction $importProducts)
    {
        try {
            $sql = file_get_contents($request->file('sql_file')->getRealPath());
            if ($sql === false) {
                throw new RuntimeException('Upload read failed.');
            }

            $counts = $importProducts->execute($sql, $request->user());

            return redirect()->route('app.products.index')->with(
                'success',
                sprintf('Imported %d categories and %d products.', $counts['categories'], $counts['products'])
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Tenant product import failed.', [
                'tenant' => tenancy()->initialized ? tenant('id') : null,
                'user_id' => $request->user()?->id,
                'exception' => $e::class,
            ]);
            report($e);

            return back()->with('error', 'The import could not be completed. Check the file format and try again.');
        }
    }
}
