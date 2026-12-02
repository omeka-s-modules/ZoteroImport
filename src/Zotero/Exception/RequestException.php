<?php
namespace ZoteroImport\Zotero\Exception;

/**
 * A request to the Zotero Web API failed.
 *
 * The message names the requested URL, which never contains the API key. The
 * code is the HTTP status, or 0 when Zotero didn't answer.
 */
class RequestException extends \RuntimeException
{
}
