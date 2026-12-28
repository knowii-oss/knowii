<?php

namespace App\Enums;

/**
 * What a person sends in a live room (#1930, ADR 0092). The values are the names of the media server in a place
 */
enum KnowiiMediaSource: string
{
    case Microphone = 'microphone';
    case Camera = 'camera';
    case Screen = 'screen_share';
    case ScreenSound = 'screen_share_audio';
}
