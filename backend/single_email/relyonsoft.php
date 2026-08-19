// =========================================================================
// imax LMS Lead Push -- 2026 -- NEW CODE, added below all original code.
// Nothing above this line was changed.
//
// Pushes every Contact Form 7 lead-capture submission to the imax LMS Lead
// Intake API in real time, ALONGSIDE the existing wpcpf7_details save in
// process_contact_form_data() above -- that function and every other line
// above this comment block is completely untouched. This listens on the
// SAME wpcf7_before_send_mail event independently and additionally sends the
// same data to imax over the API, using the exact same field keywords
// ($posted_data["your-name"], ["state"][0], ["solutionreq"], etc.) that
// process_contact_form_data() already reads.
//
// =========================================================================

add_action( 'wpcf7_before_send_mail', 'imax_push_lead_to_lms', 20 );

// First non-empty value across every field name any form on this site uses
// for "what product/solution is this about" (see my_wpcf7_form_elements()
// above for the full set of dropdown field names in use site-wide).
function imax_extract_product_text( $posted_data ) {
    $candidates = array();
    if ( ! empty( $posted_data['solutionreq'] ) ) {
        $candidates[] = is_array( $posted_data['solutionreq'] ) ? ( $posted_data['solutionreq'][0] ?? '' ) : $posted_data['solutionreq'];
    }
    if ( ! empty( $posted_data['productdata'][0] ) ) { $candidates[] = $posted_data['productdata'][0]; }
    if ( ! empty( $posted_data['productname'][0] ) ) { $candidates[] = $posted_data['productname'][0]; }
    if ( ! empty( $posted_data['trainingtype'][0] ) ) { $candidates[] = $posted_data['trainingtype'][0]; }
    if ( ! empty( $posted_data['trainingfor'][0] ) ) { $candidates[] = $posted_data['trainingfor'][0]; }
    if ( ! empty( $posted_data['supportfor'][0] ) ) { $candidates[] = $posted_data['supportfor'][0]; }
    if ( ! empty( $posted_data['complaintfor'][0] ) ) { $candidates[] = $posted_data['complaintfor'][0]; }
    foreach ( $candidates as $c ) {
        $c = trim( (string) $c );
        if ( $c !== '' ) { return $c; }
    }
    return '';
}

// Keyword -> confirmed imax catalog product name, for the 30+ project pages/
// forms across the site that were never individually added to
// $formTitleToImaxProduct above (and never will be one-by-one -- new project
// pages get added faster than this file can be hand-edited for each one).
// Example driving this: the "Saral TDS" project's own form only asks for
// state/district/phone/email -- no product dropdown at all -- so the ONLY
// signal available is the page/form's own title, which always names its
// product (e.g. "Saral TDS", "TDS Landing Page", "Saral TDS - Contact").
// Checked against BOTH the product-field text (if any) and the form title,
// most-specific phrase first so e.g. "income tax" matches before a shorter
// unrelated fragment could. Only used as a fallback tier -- see resolution
// order in imax_push_lead_to_lms() below; every already-verified exact match
// above still wins first, unchanged.
$GLOBALS['imax_keyword_to_product'] = array(
    'pf & esi'          => 'PFESI',
    'pf and esi'        => 'PFESI',
    'pfesi'             => 'PFESI',
    'income tax'        => 'Income Tax',
    'taxation suite'    => 'PRO',
    'time & attendance' => 'Biometric Offline',
    'time and attendance' => 'Biometric Offline',
    'attendance'        => 'Biometric Offline',
    'e-invoicing'       => 'E-invoicing',
    'e invoicing'       => 'E-invoicing',
    'e-sign'            => 'E-sign',
    'esign'             => 'E-sign',
    'fintrac'           => 'FinTrac',
    'xbrl'              => 'XBRL',
    'billing'           => 'Billing',
    'accounting'        => 'Accounts',
    'accounts'          => 'Accounts',
    'paypack'           => 'PayPack',
    'payroll'           => 'PayPack',
    'hrm'               => 'HRM',
    'gst'               => 'GST',
    'tds'               => 'TDS',
);

// Scans $texts (form title, product-field text, whatever's available) for
// the first matching keyword above. Returns '' if nothing matches -- caller
// falls through to the next resolution tier, never forced to guess.
function imax_infer_product_from_keywords( $texts ) {
    $haystack = strtolower( trim( implode( ' ', array_filter( $texts ) ) ) );
    if ( $haystack === '' ) {
        return '';
    }
    foreach ( $GLOBALS['imax_keyword_to_product'] as $keyword => $product ) {
        if ( strpos( $haystack, $keyword ) !== false ) {
            return $product;
        }
    }
    return '';
}

// ─── imax debug/failure log ────────────────────────────────────────────────
// One block per form submission, appended (never overwritten) -- lets us see
// exactly what a given page actually sent, which product-resolution tier
// fired, and what imax's API said back, so a page that's silently failing
// can be diagnosed from this file alone instead of guessing. Lives next to
// this theme file (always writable, no extra permissions needed).
function imax_log( $message ) {
    $log_file = get_stylesheet_directory() . '/imax_logs.log';
    file_put_contents( $log_file, '[' . date( 'Y-m-d H:i:s' ) . '] ' . $message . PHP_EOL, FILE_APPEND );
}

// Every field the visitor's browser actually posted, not just the handful of
// named variables this function reads -- so a brand-new/unexpected form's
// real field names are visible in the log instead of guessed at.
function imax_flatten_posted_data( $posted_data ) {
    $lines = array();
    foreach ( $posted_data as $key => $value ) {
        if ( is_array( $value ) ) {
            $value = implode( ', ', $value );
        }
        $lines[] = "    $key: $value";
    }
    return implode( PHP_EOL, $lines );
}

function imax_push_lead_to_lms( $contact_form ) {
    if ( ! class_exists( 'WPCF7_Submission' ) ) {
        return;
    }
    $submission = WPCF7_Submission::get_instance();
    if ( ! $submission ) {
        return;
    }

    $posted_data = $submission->get_posted_data();
    $formtitle   = $contact_form->title();
    $formid      = $contact_form->id();

    // Block entire forms by title, regardless of what fields/product text
    // they post -- for forms that should never reach imax at all (e.g. the
    // standalone "Support" form, or specific landing pages with no real
    // sales intent). Checked FIRST, before field extraction or product
    // resolution, so a landing page with no product dropdown at all still
    // gets blocked correctly. Add more titles here as needed -- match is
    // case-insensitive and exact against the form's title in CF7.
    $imaxBlockedFormTitles = array(
        'support',
        'Careers',
        'Complaints',
        'Contact form 1',
        'General Contact Form',
        'Partner',
        // 'some landing page title',
        // 'another landing page title',
    );
    if ( in_array( strtolower( trim( $formtitle ) ), $imaxBlockedFormTitles, true ) ) {
        imax_log( "SKIPPED (\"$formtitle\", form ID $formid): form title is in imax blocklist." );
        return;
    }

    imax_log( "=== Submitted: \"$formtitle\" (form ID $formid) ===" . PHP_EOL . imax_flatten_posted_data( $posted_data ) );

    // Same field keywords process_contact_form_data() already reads above.
    $yourname     = $posted_data['your-name'] ?? '';
    $yourcompany  = $posted_data['your-company'] ?? '';
    $youremail    = $posted_data['your-email'] ?? '';
    $requestphone = ! empty( $posted_data['request-phone'] ) ? $posted_data['request-phone'] : ( $posted_data['your-number'] ?? '' );
    // Some forms use a differently-named select (e.g. "district-dropdown" on
    // the Demo Request form) instead of "district"/"districts" -- check every
    // known variant so the visitor's actual pick isn't lost as blank.
    $state = '';
    foreach ( array( 'state', 'states', 'state-dropdown' ) as $state_field ) {
        if ( ! empty( $posted_data[ $state_field ] ) ) {
            $state = is_array( $posted_data[ $state_field ] ) ? ( $posted_data[ $state_field ][0] ?? '' ) : $posted_data[ $state_field ];
            break;
        }
    }
    $district = '';
    foreach ( array( 'district', 'districts', 'district-dropdown' ) as $district_field ) {
        if ( ! empty( $posted_data[ $district_field ] ) ) {
            $district = is_array( $posted_data[ $district_field ] ) ? ( $posted_data[ $district_field ][0] ?? '' ) : $posted_data[ $district_field ];
            break;
        }
    }
    // Some forms (e.g. "Payroll Demo Module-BKN Emails") only collect State,
    // with no district field at all -- store the lead with "NA" for district
    // rather than blank, so it's clear it wasn't just dropped/missed.
    if ( trim( $district ) === '' ) {
        $district = 'NA';
    }
    $yourmessage  = $posted_data['your-message'] ?? '';
    $customerid   = $posted_data['request-cusid'] ?? '';

    // A lead needs at minimum a name/company and a way to contact them --
    // skip silently rather than send a near-empty lead (e.g. the OTP or
    // Referral Partner Agreement forms, which aren't leads at all).
    $company = trim( $yourcompany ) !== '' ? $yourcompany : $yourname;
    if ( trim( $company ) === '' || trim( $requestphone ) === '' ) {
        $missing = array();
        if ( trim( $company ) === '' ) { $missing[] = 'company/name'; }
        if ( trim( $requestphone ) === '' ) { $missing[] = 'phone'; }
        imax_log( "SKIPPED (\"$formtitle\"): missing " . implode( ' and ', $missing ) . " -- not sent to imax." );
        return;
    }

    $productText = imax_extract_product_text( $posted_data );

    // "Sales", "Support", "Customer Support", "On-Site Request" and "Live Call
    // Back" are generic enquiry-type selections, not real imax products --
    // these leads must not be pushed to imax at all (skip entirely, rather
    // than falling back to a guessed product).
    $imaxBlockedProducts = array( 'saral pro gst', 'saral pro tds', 'sales', 'support', 'customer support', 'on-site request', 'on site request', 'live call back' );
    $productTextLower = strtolower( trim( $productText ) );
    if ( in_array( $productTextLower, $imaxBlockedProducts, true ) ) {
        imax_log( "SKIPPED (\"$formtitle\"): product \"$productText\" is excluded from imax push." );
        return;
    }

    // Exact phrases already verified against imax's live product catalog
    // (these came from the Demo Request form's solution dropdown). Matched
    // case-insensitively so a form re-using the same wording still resolves.
    $knownPhraseToImaxProduct = array(
        'saral hrm'         => 'HRM',
        'saral paypack'     => 'PayPack',
        'saral epfesi'      => 'ePFESI',
        'saral tds'         => 'TDS',
        'saral gst'         => 'GST',
        'saral income tax'  => 'IT',
        'saral xbrl'        => 'XBRL',
        'saral sign'        => 'Sign',
        'saral accounts'    => 'Accounts',
        'saral billing'     => 'Billing',
        'saral fintrac'     => 'finTrac',
    );

    // Form titles whose product is implied by the page itself (no dropdown
    // text to go on) -- same verified mapping used by updateleads.php.
    $formTitleToImaxProduct = array(
        'demo'               => 'RS Demo',
    );

    // Reference/campaign tag -- known forms keep their curated label;
    // anything else defaults to its own form title so it's never blank.
    $knownReference = array(
        'demo'               => 'RS Demo',
    );
    $formTitleKey = strtolower( trim( $formtitle ) );
    $reference    = $knownReference[ $formTitleKey ] ?? $formtitle;

    // Resolve the product to send: verified exact phrase > verified form
    // title > keyword match against the product text and/or the form title
    // itself (covers every project page not individually hardcoded above,
    // including ones with no product field at all -- e.g. a dedicated
    // "Saral TDS" page infers TDS purely from its own title) > the visitor's
    // own raw text (let imax try to match it against its real product list)
    // > a safe last-resort default if nothing at all was entered anywhere.
    $productTextKey = strtolower( $productText );
    if ( isset( $knownPhraseToImaxProduct[ $productTextKey ] ) ) {
        $resolvedProduct = $knownPhraseToImaxProduct[ $productTextKey ];
        $resolutionTier  = 'known phrase';
    } elseif ( isset( $formTitleToImaxProduct[ $formTitleKey ] ) ) {
        $resolvedProduct = $formTitleToImaxProduct[ $formTitleKey ];
        $resolutionTier  = 'known form title';
    } elseif ( ( $keywordProduct = imax_infer_product_from_keywords( array( $productText, $formtitle ) ) ) !== '' ) {
        $resolvedProduct = $keywordProduct;
        $resolutionTier  = 'keyword match';
    } elseif ( $productText !== '' ) {
        $resolvedProduct = $productText; // sent as-is; imax matches it by name if it exists
        $resolutionTier  = 'raw passthrough';
    } else {
        $resolvedProduct = 'PayPack'; // nothing entered anywhere -- safe default, never blocks the lead
        $resolutionTier  = 'default fallback';
    }
    imax_log( "(\"$formtitle\") product text = \"$productText\" -> resolved \"$resolvedProduct\" via $resolutionTier." );

    // Lead source is driven by the resolved PRODUCT, not the page/form it came
    // from -- Accounts/Billing leads are always "SAB Web Demo" and Payroll-
    // family leads (PayPack/HRM/PFESI) are always "SPP Web Demo", regardless
    // of which form-title reference was set above.
    if ( in_array( $resolvedProduct, array( 'Accounts', 'Billing' ), true ) ) {
        $reference = 'SAB Web Demo';
    } elseif ( in_array( $resolvedProduct, array( 'PayPack', 'HRM', 'PFESI' ), true ) ) {
        $reference = 'SPP Web Demo';
    }

    // Phone normalisation -- same rule as the imax-side bridge.
    $phone = str_replace( array( ' ', '+', '-' ), '', $requestphone );
    if ( strlen( $phone ) > 10 ) {
        $phone = substr( $phone, -10 );
    }

    $baseRemarks = trim( $yourmessage . ( $customerid ? " | Customer ID: $customerid" : '' ) );

    $payload = array(
        'company'   => $company,
        'name'      => $yourname !== '' ? $yourname : $company,
        'cell'      => $phone,
        'email'     => $youremail,
        'product'   => $resolvedProduct,
        'state'     => $state,
        'district'  => $district,
        'reference' => $reference,
        'remarks'   => $baseRemarks,
    );

    // This call is intentionally blocking (short timeout) rather than
    // fire-and-forget: we need to read the response to know whether the
    // product resolved, so an unrecognised product can be retried with a
    // safe fallback instead of the lead being silently lost. Worst case this
    // adds a few seconds to the visitor's submit -- accepted trade-off for
    // guaranteed data capture across every page/form on the site.
    $args = array(
        'headers'   => array(
            'Content-Type' => 'application/json',
            'X-API-Key'    => 'imax_f2f854551fe14d43d29d7a9cf433ec8ea25a7dd778cd7746',
        ),
        'timeout'   => 6,
        'blocking'  => true,
        'sslverify' => false, // imax currently serves a self-signed certificate
    );

    $args['body'] = wp_json_encode( $payload );
    $response = wp_remote_post( 'https://172.232.103.142/backend/lead_intake_api.php', $args );

    $needs_retry = false;
    if ( is_wp_error( $response ) ) {
        // Network-level failure -- nothing a product retry can fix.
        imax_log( "(\"$formtitle\") API call FAILED (network error): " . $response->get_error_message() );
    } else {
        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        imax_log( "(\"$formtitle\") API response: HTTP $code -- " . wp_remote_retrieve_body( $response ) );
        if ( $code === 400 && ! empty( $body['message'] ) && stripos( $body['message'], 'Unknown product' ) !== false ) {
            $needs_retry = true;
        }
        // 200 success, or 409 duplicate: nothing more to do either way.
    }

    if ( $needs_retry ) {
        // The visitor's own product text didn't match anything in imax's
        // catalog -- never drop the lead. Resend with a safe fallback
        // product and preserve exactly what they typed/selected in remarks.
        imax_log( "(\"$formtitle\") product \"$resolvedProduct\" not recognised by imax -- retrying with fallback \"PayPack\"." );
        $payload['product'] = 'PayPack';
        $payload['remarks'] = trim( "Requested product (not in catalog): {$productText}" . ( $baseRemarks !== '' ? " | {$baseRemarks}" : '' ) );
        $args['body'] = wp_json_encode( $payload );
        $retry_response = wp_remote_post( 'https://172.232.103.142/backend/lead_intake_api.php', $args );
        if ( is_wp_error( $retry_response ) ) {
            imax_log( "(\"$formtitle\") RETRY FAILED (network error): " . $retry_response->get_error_message() );
        } else {
            imax_log( "(\"$formtitle\") RETRY response: HTTP " . wp_remote_retrieve_response_code( $retry_response ) . " -- " . wp_remote_retrieve_body( $retry_response ) );
        }
    }
}