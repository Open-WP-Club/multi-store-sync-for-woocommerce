<?php
/**
 * Remote Error Explainer
 * Turns WooCommerce's validation errors for a product or variation into messages that say what to fix
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The remote store answers in its own language, so errors are recognised by WooCommerce's
 * machine-readable code. Errors that the same request can never get past carry a phrase the
 * queue knows (see WC_Multi_Store_Queue_Manager::record_item_failure()), so they go to the
 * dead letter queue on the first attempt instead of being retried.
 */
class WC_Multi_Store_Remote_Error_Explainer {

    /** Phrase of a value that another product already uses: never retried. */
    public const DUPLICATE_PHRASE = 'is already used by another product';

    /** Phrase of a GTIN the remote store does not accept: never retried. */
    public const INVALID_GTIN_PHRASE = 'is not accepted as a GTIN';

    /** Phrase of a downloadable file the remote store refuses: never retried. */
    public const REFUSED_DOWNLOAD_PHRASE = 'refused a downloadable file';

    /**
     * Explain an error of one product or variation write.
     *
     * @param string $code WooCommerce error code
     * @param mixed $data Error data of the remote response; WooCommerce names the owner of a duplicate in resource_id
     * @param string $remote_message The remote store's own message, in its language
     * @param array $sent Product or variation data that was sent
     * @param string $subject What could not be saved, such as "remote product #5"
     * @param int $own_remote_id Remote ID of what was written, 0 for a create
     * @return string|null Message, or null for an error this class does not know
     */
    public static function explain(string $code, mixed $data, string $remote_message, array $sent, string $subject, int $own_remote_id = 0): ?string {
        $owner_id = is_array($data) ? (int) ($data['resource_id'] ?? 0) : 0;
        if ($owner_id === $own_remote_id) {
            $owner_id = 0;
        }
        $owner = $owner_id > 0 ? sprintf(' (remote product or variation #%d)', $owner_id) : '';

        switch ($code) {
            case 'product_invalid_global_unique_id':
                return sprintf(
                    '%s %s on the remote store%s, so %s could not be saved. Fix or remove the duplicate GTIN (UPC, EAN or ISBN) on the remote store.',
                    self::value('GTIN', $sent['global_unique_id'] ?? ''),
                    self::DUPLICATE_PHRASE,
                    $owner,
                    $subject
                );

            case 'product_invalid_sku':
            case 'woocommerce_rest_product_sku_unique':
                return sprintf(
                    '%s %s on the remote store%s, so %s could not be saved. Fix or remove the duplicate on the remote store.',
                    self::value('SKU', $sent['sku'] ?? ''),
                    self::DUPLICATE_PHRASE,
                    $owner,
                    $subject
                );

            case 'product_invalid_global_unique_id_format':
                return sprintf(
                    '%s %s, UPC, EAN or ISBN by the remote store, so %s could not be saved. Correct it on this site; the remote store said: %s',
                    self::value('GTIN', $sent['global_unique_id'] ?? ''),
                    self::INVALID_GTIN_PHRASE,
                    $subject,
                    $remote_message
                );

            case 'product_invalid_download':
                $folders = self::download_folders($sent['downloads'] ?? []);
                return sprintf(
                    'The remote store %s of %s: %s Add %s to WooCommerce > Settings > Products > Approved download directories on the remote store, or turn off downloadable file sync.',
                    self::REFUSED_DOWNLOAD_PHRASE,
                    $subject,
                    $remote_message,
                    $folders !== [] ? implode(', ', $folders) : 'the folder of the file'
                );

            // These can be temporary (a timeout, a firewall or an overloaded site), so they are retried.
            case 'woocommerce_product_image_upload_error':
            case 'woocommerce_variation_image_upload_error':
                return sprintf(
                    'The remote store could not download an image from this site, so %s could not be saved. Check that the image URL opens from the remote server (firewall, hotlink protection) and that the remote store accepts its format. The remote store said: %s',
                    $subject,
                    $remote_message
                );

            case 'woocommerce_product_invalid_image_id':
            case 'woocommerce_variation_invalid_image_id':
                return sprintf(
                    'The remote store did not get an image it could use, so %s could not be saved. The image URL may return a web page instead of the image (firewall, hotlink protection, login), or the image was deleted on the remote store. The remote store said: %s',
                    $subject,
                    $remote_message
                );
        }

        return null;
    }

    /**
     * Whether a message is about data that the same request can never get past.
     *
     * @param string $message Failure message
     */
    public static function is_permanent(string $message): bool {
        return str_contains($message, self::DUPLICATE_PHRASE)
            || str_contains($message, self::INVALID_GTIN_PHRASE)
            || str_contains($message, self::REFUSED_DOWNLOAD_PHRASE);
    }

    /** "GTIN "123"", or "The GTIN" when the value is not known. */
    private static function value(string $label, mixed $value): string {
        $value = is_scalar($value) ? (string) $value : '';

        return $value !== '' ? sprintf('%s "%s"', $label, $value) : 'The ' . $label;
    }

    /**
     * Folders of the downloadable files sent, as approved download directories take them.
     *
     * @param mixed $downloads Downloads sent, each with a file URL
     * @return string[]
     */
    private static function download_folders(mixed $downloads): array {
        $folders = [];
        foreach (is_array($downloads) ? $downloads : [] as $download) {
            $file = is_array($download) ? (string) ($download['file'] ?? '') : '';
            $slash = strrpos($file, '/');
            if ($slash !== false && preg_match('#^https?://#i', $file)) {
                $folders[] = substr($file, 0, $slash + 1);
            }
        }

        return array_values(array_unique($folders));
    }
}
