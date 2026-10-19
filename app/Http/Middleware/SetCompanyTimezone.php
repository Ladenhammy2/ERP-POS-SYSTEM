<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetCompanyTimezone
{
    public function handle(Request $request, Closure $next): Response
    {
        $companyId = session('current_company_id');

        if ($companyId) {
            $company = Company::find($companyId);

            if ($company && $company->timezone) {
                config(['app.timezone' => $company->timezone]);
            }
        }

        return $next($request);
    }
}
