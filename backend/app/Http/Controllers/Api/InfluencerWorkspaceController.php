<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InfluencerWorkspaceController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $profile = DB::table('influencer_profiles')->where('user_id', $userId)->first();
        $accounts = DB::table('influencer_social_accounts')->where('user_id', $userId)->orderBy('platform_code')->get();

        return response()->json([
            'profile' => $profile,
            'social_accounts' => $accounts,
            'summary' => [
                'profile_status' => $profile->status ?? 'not_started',
                'connected_channels' => $accounts->count(),
                'total_followers' => (int) $accounts->sum('follower_count'),
                'verified_channels' => $accounts->where('verification_status', 'verified')->count(),
                'pending_channels' => $accounts->where('verification_status', 'pending')->count(),
                'unverified_channels' => $accounts->where('verification_status', 'unverified')->count(),
            ],
        ]);
    }

    public function submitProfile(Request $request): JsonResponse
    {
        $profile = DB::table('influencer_profiles')->where('user_id', $request->user()->id)->first();
        abort_unless($profile, 422, 'Complete your influencer profile before submitting it for review.');
        abort_if(empty($profile->display_name), 422, 'A display name is required before review.');

        DB::table('influencer_profiles')->where('id', $profile->id)->update([
            'status' => 'pending',
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => 'Influencer profile submitted for review.',
            'profile' => DB::table('influencer_profiles')->find($profile->id),
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $profiles = DB::table('influencer_profiles as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->select('p.*', 'u.name as user_name', 'u.email as user_email')
            ->when($request->filled('status'), fn ($query) => $query->where('p.status', $request->string('status')->toString()))
            ->orderByDesc('p.updated_at')
            ->paginate(30);

        $channels = DB::table('influencer_social_accounts as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->select('a.*', 'u.name as user_name', 'u.email as user_email')
            ->when($request->filled('verification_status'), fn ($query) => $query->where('a.verification_status', $request->string('verification_status')->toString()))
            ->orderByDesc('a.updated_at')
            ->paginate(30, ['*'], 'channels_page');

        return response()->json(['profiles' => $profiles, 'channels' => $channels]);
    }

    public function reviewProfile(Request $request, int $profile): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])]]);
        $record = DB::table('influencer_profiles')->where('id', $profile)->first();
        abort_unless($record, 404);

        DB::table('influencer_profiles')->where('id', $profile)->update([
            'status' => $data['status'],
            'updated_at' => now(),
        ]);

        return response()->json(['profile' => DB::table('influencer_profiles')->find($profile)]);
    }

    public function reviewChannel(Request $request, int $account): JsonResponse
    {
        $data = $request->validate(['verification_status' => ['required', Rule::in(['verified', 'rejected'])]]);
        $record = DB::table('influencer_social_accounts')->where('id', $account)->first();
        abort_unless($record, 404);

        DB::table('influencer_social_accounts')->where('id', $account)->update([
            'verification_status' => $data['verification_status'],
            'updated_at' => now(),
        ]);

        return response()->json(['social_account' => DB::table('influencer_social_accounts')->find($account)]);
    }

    public function show(Request $request): JsonResponse
    {
        $profile = DB::table('influencer_profiles')->where('user_id', $request->user()->id)->first();
        $accounts = DB::table('influencer_social_accounts')->where('user_id', $request->user()->id)->orderBy('platform_code')->get();
        return response()->json(['profile' => $profile, 'social_accounts' => $accounts]);
    }

    public function saveProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['required', 'string', 'max:120'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'content_niche' => ['nullable', 'string', 'max:100'],
            'primary_language' => ['nullable', 'string', 'max:40'],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'website_url' => ['nullable', 'url', 'max:2048'],
        ]);
        $existing = DB::table('influencer_profiles')->where('user_id', $request->user()->id)->first();
        if ($existing) {
            DB::table('influencer_profiles')->where('id', $existing->id)->update($data + ['updated_at' => now()]);
            $profile = DB::table('influencer_profiles')->find($existing->id);
        } else {
            $id = DB::table('influencer_profiles')->insertGetId($data + [
                'user_id' => $request->user()->id, 'status' => 'draft',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $profile = DB::table('influencer_profiles')->find($id);
        }
        return response()->json(['profile' => $profile]);
    }

    public function addSocialAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'platform_code' => ['required', 'string', Rule::in(['instagram', 'tiktok', 'youtube', 'facebook', 'x', 'pinterest', 'other'])],
            'handle' => ['required', 'string', 'max:120'],
            'profile_url' => ['required', 'url', 'max:2048'],
            'follower_count' => ['sometimes', 'integer', 'min:0', 'max:10000000000'],
            'engagement_rate' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
        ]);
        $id = DB::table('influencer_social_accounts')->insertGetId($data + [
            'user_id' => $request->user()->id,
            'verification_status' => 'unverified',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return response()->json(['social_account' => DB::table('influencer_social_accounts')->find($id)], 201);
    }

    public function updateSocialAccount(Request $request, int $account): JsonResponse
    {
        $record = DB::table('influencer_social_accounts')->where('id', $account)->where('user_id', $request->user()->id)->first();
        abort_unless($record, 404);
        $data = $request->validate([
            'platform_code' => ['sometimes', 'required', 'string', Rule::in(['instagram', 'tiktok', 'youtube', 'facebook', 'x', 'pinterest', 'other'])],
            'handle' => ['sometimes', 'required', 'string', 'max:120'],
            'profile_url' => ['sometimes', 'required', 'url', 'max:2048'],
            'follower_count' => ['sometimes', 'integer', 'min:0', 'max:10000000000'],
            'engagement_rate' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
        ]);
        DB::table('influencer_social_accounts')->where('id', $account)->update($data + ['updated_at' => now()]);
        return response()->json(['social_account' => DB::table('influencer_social_accounts')->find($account)]);
    }

    public function deleteSocialAccount(Request $request, int $account): JsonResponse
    {
        $deleted = DB::table('influencer_social_accounts')->where('id', $account)->where('user_id', $request->user()->id)->delete();
        abort_unless($deleted, 404);
        return response()->json(['message' => 'Social account removed.']);
    }
}
