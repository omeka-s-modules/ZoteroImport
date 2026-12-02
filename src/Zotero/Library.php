<?php
namespace ZoteroImport\Zotero;

/**
 * A Zotero library: a user's or a group's.
 */
class Library
{
    /**
     * @var string "users" or "groups"
     */
    protected $type;

    /**
     * @var int
     */
    protected $id;

    /**
     * @param string $type "user" or "group"
     * @param int|string $id
     * @throws \InvalidArgumentException
     */
    public function __construct($type, $id)
    {
        switch ($type) {
            case 'user':
            case 'users':
                $this->type = 'users';
                break;
            case 'group':
            case 'groups':
                $this->type = 'groups';
                break;
            default:
                throw new \InvalidArgumentException('Invalid Zotero library type');
        }
        if (!ctype_digit((string) $id)) {
            throw new \InvalidArgumentException('Invalid Zotero library ID');
        }
        $this->id = (int) $id;
    }

    /**
     * Get the library's path in the Zotero Web API, such as "/users/12345".
     *
     * @return string
     */
    public function getPath()
    {
        return sprintf('/%s/%s', $this->type, $this->id);
    }

    /**
     * Check whether an API key can read this library.
     *
     * @param array $key The key's user ID and access, from
     *   Client::getCurrentKey()
     * @return bool
     */
    public function isReadableWith(array $key)
    {
        if ('users' === $this->type) {
            // The key belongs to this user and has user library access.
            return isset($key['userID'], $key['access']['user']['library'])
                && $this->id === (int) $key['userID'];
        }
        // The key has access to all of the user's groups, or to this one.
        return isset($key['access']['groups']['all']['library'])
            || isset($key['access']['groups'][$this->id]['library']);
    }
}
