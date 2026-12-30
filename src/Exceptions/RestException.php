<?php
namespace DreamFactory\Core\Exceptions;

use Symfony\Component\HttpFoundation\Response;

/**
 * RestException
 * Represents an exception caused by REST API operations of end-users.
 *
 * The HTTP error code can be obtained via {@link statusCode}.
 */
class RestException extends DfServiceException
{
    //*************************************************************************
    //* Members
    //*************************************************************************

    /**
     * @var int HTTP status code, such as 403, 404, 500, etc.
     */
    protected $statusCode;

    /**
     * @var array HTTP headers sent with the error response, such as Retry-After.
     */
    protected $headers = [];

    //*************************************************************************
    //* Methods
    //*************************************************************************

    /**
     * Constructor.
     *
     * @param int    $status  HTTP status code, such as 404, 500, etc.
     * @param string $message error message
     * @param int    $code    error code
     * @param mixed  $previous
     * @param mixed  $context Additional information for downstream consumers
     */
    public function __construct($status, $message = null, $code = null, $previous = null, $context = null)
    {
        $this->statusCode = $status;
        $code = $code ?: $this->statusCode;

        if (is_null($message)) {
            $message = Response::$statusTexts[$code];
        } elseif (!is_string($message)) {
            $message = strval($message);
        }

        parent::__construct($message, $code, $previous, $context);

        //Todo:
        error_log(
            'REST Exception #' . $code . ' > ' . $message
        /*,
        array(
            'host'        => IfSet::get( $_SERVER, 'HTTP_HOST', \gethostname() ),
            'request_uri' => IfSet::get( $_SERVER, 'REQUEST_URI' ),
            'source_ip'   => IfSet::get( $_SERVER, 'REMOTE_ADDR' ),
            'sapi_name'   => \php_sapi_name(),
        )*/
        );
    }

    /**
     * @param int $statusCode
     *
     * @return RestException
     */
    public function setStatusCode($statusCode)
    {
        $this->statusCode = $statusCode;

        return $this;
    }

    /**
     * Status of the answer and the code in its body, which are the same unless a code was given.
     *
     * @param int $status
     *
     * @return $this
     */
    public function answerWith($status)
    {
        $this->statusCode = $this->code = $status;

        return $this;
    }

    /**
     * @return int
     */
    public function getStatusCode()
    {
        return $this->statusCode;
    }

    /**
     * @param array $headers HTTP headers to send with the error response
     *
     * @return $this
     */
    public function setHeaders(array $headers)
    {
        $this->headers = $headers;

        return $this;
    }

    /**
     * @return array HTTP headers to send with the error response
     */
    public function getHeaders()
    {
        return $this->headers;
    }

    public function toArray()
    {
        $out = parent::toArray();
        $out['status_code'] = $this->statusCode;

        return $out;
    }
}
