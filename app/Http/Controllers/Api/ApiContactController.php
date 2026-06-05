<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use App\Helpers\SearchHelper;
use App\Models\Contact\Contact;
use Illuminate\Http\JsonResponse;
use App\Jobs\UpdateLastConsultedDate;
use Illuminate\Database\QueryException;
use App\Services\Contact\Contact\SetMeContact;
use Illuminate\Validation\ValidationException;
use App\Services\Contact\Contact\CreateContact;
use App\Services\Contact\Contact\UpdateContact;
use App\Services\Contact\Contact\DestroyContact;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\Contact\Contact\DeleteMeContact;
use App\Services\Contact\Contact\UpdateWorkInformation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Http\Resources\Contact\Contact as ContactResource;
use App\Services\Contact\Contact\UpdateContactIntroduction;
use App\Services\Contact\Contact\UpdateContactFoodPreferences;

class ApiContactController extends ApiController
{
    /**
     * Instantiate a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('limitations')->only('setMe');
        parent::__construct();
    }

    /**
     * Get the list of the contacts.
     * We will only retrieve the contacts that are "real", not the partials
     * ones.
     *
     * @param  Request  $request
     * @return JsonResource|JsonResponse
     */
    public function index(Request $request)
    {
        $tagIds = $this->getRequestedTagIds($request);

        if ($request->input('query')) {
            $needle = rawurldecode($request->input('query'));

            try {
                $contacts = SearchHelper::searchContacts(
                    $needle,
                    $this->sortColumn(),
                    $this->sortDirection
                )
                    ->real()
                    ->when(! empty($tagIds), function ($query) use ($tagIds) {
                        return $query->taggedWithAll($tagIds);
                    })
                    ->paginate($this->getLimitPerPage());
            } catch (QueryException $e) {
                return $this->respondInvalidQuery();
            }

            return ContactResource::collection($contacts)->additional([
                'meta' => [
                    'query' => $needle,
                ],
            ]);
        }

        try {
            $contacts = auth()->user()->account->contacts()
                            ->real()
                            ->active()
                            ->when(! empty($tagIds), function ($query) use ($tagIds) {
                                return $query->taggedWithAll($tagIds);
                            })
                            ->when($this->sort === 'name', function ($query) {
                                // Contacts have no single "name" column; order by
                                // last then first name.
                                return $query->orderBy('last_name', $this->sortDirection)
                                             ->orderBy('first_name', $this->sortDirection);
                            }, function ($query) {
                                return $query->orderBy($this->sort, $this->sortDirection);
                            })
                            ->paginate($this->getLimitPerPage());
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return ContactResource::collection($contacts);
    }

    /**
     * Accept `name` / `-name` as a sort criteria for contacts in addition to the
     * timestamp criteria allowed globally (the documented example uses
     * `?tags[]=1&tags[]=2&sort=name`). Scoped to this controller so other API
     * resources keep their original sort whitelist.
     *
     * @param  string  $criteria
     * @return self
     */
    public function setSortCriteria($criteria)
    {
        if (in_array($criteria, ['name', '-name'], true)) {
            $this->setSQLOrderByQuery($criteria);

            return $this;
        }

        return parent::setSortCriteria($criteria);
    }

    /**
     * Resolve the sort criteria to a concrete, orderable column. "name" maps to
     * the contact's last name (first name is used as a tie-breaker elsewhere).
     *
     * @return string
     */
    private function sortColumn(): string
    {
        return $this->sort === 'name' ? 'last_name' : $this->sort;
    }

    /**
     * Extract the list of tag ids the contacts should be filtered by, from the
     * `tags[]` query parameter (e.g. ?tags[]=1&tags[]=2). Only integer ids are
     * kept; AND logic is applied through Contact::scopeTaggedWithAll().
     *
     * @param  Request  $request
     * @return array
     */
    private function getRequestedTagIds(Request $request): array
    {
        $tags = $request->input('tags', []);

        if (! is_array($tags)) {
            $tags = [$tags];
        }

        return collect($tags)
            ->filter(function ($id) {
                return is_numeric($id);
            })
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Get the detail of a given contact.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return ContactResource|JsonResponse
     */
    public function show(Request $request, int $id)
    {
        try {
            $contact = Contact::where('account_id', auth()->user()->account_id)
                ->where('id', $id)
                ->firstOrFail();
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        }

        UpdateLastConsultedDate::dispatch($contact);

        return new ContactResource($contact);
    }

    /**
     * Store the contact.
     *
     * @param  Request  $request
     * @return ContactResource|JsonResponse
     */
    public function store(Request $request)
    {
        try {
            $contact = app(CreateContact::class)->execute(
                $request->except(['account_id'])
                    +
                    [
                        'account_id' => auth()->user()->account_id,
                        'author_id' => auth()->user()->id,
                    ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Update the contact.
     *
     * @param  Request  $request
     * @return ContactResource|JsonResponse
     */
    public function update(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContact::class)->execute(
                $request->except(['account_id', 'contact_id'])
                    +
                    [
                        'contact_id' => $contactId,
                        'account_id' => auth()->user()->account_id,
                        'author_id' => auth()->user()->id,
                    ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Delete a contact.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function destroy(Request $request, $contactId)
    {
        $data = [
            'account_id' => auth()->user()->account_id,
            'contact_id' => $contactId,
        ];
        DestroyContact::dispatch($data);

        return $this->respondObjectDeleted($contactId);
    }

    /**
     * Set a contact as 'me'.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return string
     */
    public function setMe(Request $request, $contactId)
    {
        $data = [
            'contact_id' => $contactId,
            'account_id' => auth()->user()->account_id,
            'user_id' => auth()->user()->id,
        ];

        try {
            app(SetMeContact::class)->execute($data);
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        }

        return $this->respond(['true']);
    }

    /**
     * Removes contact as 'me' association.
     *
     * @param  Request  $request
     * @return string
     */
    public function removeMe(Request $request)
    {
        $data = [
            'account_id' => auth()->user()->account_id,
            'user_id' => auth()->user()->id,
        ];

        app(DeleteMeContact::class)->execute($data);

        return $this->respond(['true']);
    }

    /**
     * Set the contact career.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function updateWork(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateWorkInformation::class)->execute(
                $request->except(['account_id', 'contact_id'])
                + [
                    'contact_id' => $contactId,
                    'account_id' => auth()->user()->account_id,
                    'author_id' => auth()->user()->id,
                ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Set the contact food preferences.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function updateFoodPreferences(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContactFoodPreferences::class)->execute(
                $request->except(['account_id', 'contact_id'])
                + [
                    'contact_id' => $contactId,
                    'account_id' => auth()->user()->account_id,
                ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Set how you met the contact.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function updateIntroduction(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContactIntroduction::class)->execute(
                $request->except(['account_id', 'contact_id'])
                + [
                    'contact_id' => $contactId,
                    'account_id' => auth()->user()->account_id,
                ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }
}
