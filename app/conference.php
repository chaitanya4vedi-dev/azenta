<?php
declare(strict_types=1);

function conferenceConfig(): ?array {
    $path=dirname(__DIR__).'/config.php';
    $config=is_file($path)?require $path:[];
    $media=$config['conference']??[];
    if (empty($media['url'])) {
        $private=dirname(__DIR__).'/azenta-conference.json';
        if (is_readable($private)) $media=json_decode(file_get_contents($private),true)??[];
    }
    foreach (['url','key','secret'] as $field) {
        if (!is_string($media[$field]??null) || $media[$field]==='') return null;
    }
    $url=parse_url($media['url']);
    if (!$url || ($url['scheme']??null)!=='wss' || empty($url['host'])
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) return null;
    if (!preg_match('~^wss://[A-Za-z0-9.-]+(?::[0-9]{1,5})?/?$~D',$media['url'])) return null;
    return $media;
}

function issueConferenceToken(array $user,int $meetingId): never {
    $meeting=one('SELECT id,title,cancelled_at FROM meetings WHERE org=? AND id=?',[$user['org'],$meetingId]);
    allow((bool)$meeting);
    if ($meeting['cancelled_at']!==null) fail('This meeting has been cancelled.');
    $media=conferenceConfig();
    if (!$media) fail('Native calling is unavailable for this workspace.');
    $now=time();
    $claims=[
        'iss'=>$media['key'],
        'sub'=>'azenta-'.(int)$user['id'].'-'.bin2hex(random_bytes(8)),
        'name'=>$user['name'],
        'nbf'=>$now-5,
        'exp'=>$now+120,
        'video'=>[
            'room'=>'azenta-'.(int)$user['org'].'-meeting-'.$meetingId,
            'roomJoin'=>true,
            'canSubscribe'=>true,
            'canPublish'=>true,
            'canPublishSources'=>['camera','microphone'],
            'canPublishData'=>false,
        ],
    ];
    $unsigned=b64url('{"alg":"HS256","typ":"JWT"}').'.'.b64url(json_encode($claims,JSON_THROW_ON_ERROR));
    $token=$unsigned.'.'.b64url(hash_hmac('sha256',$unsigned,$media['secret'],true));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['serverUrl'=>$media['url'],'participantToken'=>$token,'title'=>$meeting['title']],JSON_THROW_ON_ERROR);
    exit;
}

function conferencePage(array $user,int $meetingId): void {
    $meeting=one('SELECT id,title,cancelled_at FROM meetings WHERE org=? AND id=?',[$user['org'],$meetingId]);
    allow((bool)$meeting);
    if ($meeting['cancelled_at']!==null) fail('This meeting has been cancelled.');
    $media=conferenceConfig();
    if (!$media || $user['expires']<indiaToday() || !is_readable(dirname(__DIR__).'/public/conference-sdk.js')) {
        fail('Calling is unavailable for this workspace.');
    }
    $endpoint=rtrim($media['url'],'/');
    $https='https://'.substr($endpoint,6);
    header("Content-Security-Policy: default-src 'self'; connect-src 'self' $endpoint $https; script-src 'self'; style-src 'self'; media-src 'self' blob:; img-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    echo '<a href="/?p=meetings">Back to meetings</a>';
    intro('Azenta call',$meeting['title']);
    echo '<section class="panel conference" data-meeting="'.(int)$meeting['id'].'" data-csrf="'.h($_SESSION['csrf']).'">';
    echo '<p id="call-state" role="status">Your microphone and camera start off.</p><div class="call-controls">';
    echo '<button type="button" id="call-join">Join call</button><button type="button" id="call-mic" disabled>Unmute</button>';
    echo '<button type="button" id="call-camera" disabled>Turn camera on</button><button type="button" id="call-leave" disabled>Leave call</button>';
    echo '<button type="button" id="call-play-audio" hidden>Enable call audio</button>';
    echo '</div><div id="call-videos" class="call-videos"></div><div id="call-audio"></div></section>';
    echo '<script defer src="/?p=conference_asset&amp;name=sdk"></script><script defer src="/?p=conference_asset&amp;name=client"></script>';
}
