<?php

// Register chunk filter if not found
if (!array_key_exists('chunk', stream_get_filters())) {
    stream_filter_register('chunk', 'Wpqrt_Vendor_\Http\Message\Encoding\Filter\Chunk');
}
