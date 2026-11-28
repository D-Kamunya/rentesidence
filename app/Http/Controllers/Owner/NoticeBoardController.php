<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\NoticeBoardRequest;
use App\Services\NoticeBoardService;
use App\Services\PropertyService;
use App\Traits\ResponseTrait;
use Illuminate\Http\Request;

class NoticeBoardController extends Controller
{
    use ResponseTrait;
    public $noticeboardService;
    public $propertyService;

    public function __construct()
    {
        $this->noticeboardService = new NoticeBoardService;
        $this->propertyService = new PropertyService;
    }

    public function index(Request $request)
    {
        // Core feature — never gated on the owner's subscription (a lapsed plan must not
        // cut tenants off from maintenance tickets / notices).
        $data['pageTitle'] = __('Notice Board');
        $data['properties'] = $this->propertyService->getAll();
        if ($request->ajax()) {
            return $this->noticeboardService->getAllData();
        }
        return view('owner.noticeboards.index', $data);
    }

    public function store(NoticeBoardRequest $request)
    {
        return $this->noticeboardService->store($request);
    }

    public function getInfo(Request $request)
    {
        $data = $this->noticeboardService->getInfo($request->id);
        return $this->success($data);
    }

    public function delete($id)
    {
        return $this->noticeboardService->deleteById($id);
    }
}
