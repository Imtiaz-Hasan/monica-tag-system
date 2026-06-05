<?php

namespace App\Models\Contact;

use App\Models\Account\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = ['id'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'name_slug',
        'tag_category',
        'color',
        'account_id',
    ];

    /**
     * Get the account record associated with the tag.
     */
    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Get the contacts record associated with the tag.
     *
     * Tags are linked to their entities through the polymorphic `taggables`
     * pivot table, so this is the inverse side of Contact::tags().
     */
    public function contacts()
    {
        return $this->morphedByMany(Contact::class, 'taggable')->withPivot('account_id')->withTimestamps();
    }

    /**
     * Get the tags with the contact count.
     */
    public static function contactsCount()
    {
        return DB::table('taggables')->selectRaw('COUNT(taggables.taggable_id) AS contact_count, tags.name, taggables.tag_id AS id')
                    ->join('tags', function ($join) {
                        $join->on('tags.id', '=', 'taggables.tag_id')
                           ->on('tags.account_id', '=', 'taggables.account_id');
                    })
                    ->join('contacts', function ($join) {
                        $join->on('contacts.id', '=', 'taggables.taggable_id')
                           ->on('contacts.account_id', '=', 'taggables.account_id');
                    })
                    ->where('taggables.taggable_type', Contact::class)
                    ->where([
                        'tags.account_id' => auth()->user()->account_id,
                        'contacts.address_book_id' => null,
                    ])
                    ->groupBy('taggables.tag_id', 'tags.name')
                    ->get()
                    ->sortByCollator('name');
    }
}
