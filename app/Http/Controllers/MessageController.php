<?php

namespace App\Http\Controllers;

use App\Events\MessageCreated;
use App\Events\MessageDeleted;
use App\Http\Requests\MessageCreateRequest;
use App\Http\Resources\MessageCollection;
use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class MessageController extends Controller
{
    public function destroy(Message $message)
    {
        $user = Auth::guard('simple')->user();

        if ($message->user()->isNot($user)) {
            abort(403);
        }

        $messageRoom = $message->messageRoom;

        $message->delete();

        broadcast(new MessageDeleted($messageRoom->getKey()))->toOthers();

        return response()->noContent();
    }

    public function store(MessageCreateRequest $request)
    {
        $user = Auth::guard('simple')->user();

        abort_if(is_null($user->current_room_id), 403);

        $messageContent = $request->input('message_content');
        $endAt = $request->input('end_at');
        $isHatched = $request->boolean('is_hatched');

        $endAtDateTimeString = $this->getEndAtDateTimeString($isHatched, $endAt);

        $message = Message::create([
            'message_content' => $messageContent,
            'message_room_id' => $user->current_room_id,
            'user_id' => $user->id,
            'end_at' => $endAtDateTimeString,
        ]);

        broadcast(new MessageCreated($message))->toOthers();

        return response()->json('', 201);
    }

    public function index()
    {
        $user = Auth::guard('simple')->user();

        abort_if(is_null($user->currentMessageRoom), 403);

        $messages = Message::whereMessageRoomId($user->current_room_id)->orderByDesc('end_at')->take(20)->get()->sortBy('end_at');

        return MessageCollection::make($messages);
    }

    private function getEndAtDateTimeString(bool $isHatched, ?string $endAtString = null): string
    {
        if (blank($endAtString)) {
            return now()->toDateTimeString();
        }

        $hours = substr($endAtString, 0, 2);
        $minutes = substr($endAtString, 2, 2);

        // Create a Carbon instance for today with the provided time
        $now = Carbon::now();
        $providedTime = Carbon::createFromTime($hours, $minutes, 0, $now->timezone)->subHours(8);

        if (! $isHatched) {
            $providedTime->addMinutes(45);
        }

        // If the provided time is less than the current time, add one day
        if ($providedTime->lessThan($now)) {
            $providedTime->addDay();
        }

        // Format the date-time string
        return $providedTime->toDateTimeString();
    }
}
