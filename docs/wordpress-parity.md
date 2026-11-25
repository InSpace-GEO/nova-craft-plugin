# WordPress behavior to preserve

Reference revision [75e9e1e](https://github.com/InSpace-GEO/nova-wordpress-plugin/tree/75e9e1e41a0bd997f4f4d3c0412fdba570dd2d1b). These cases define acceptance for the native CMS writer. Each needs a test with this CMS's own content, permissions, and renderer before claiming support.

| Condition | Expected result |
| --- | --- |
| Optional field or SEO metadata absent | Preserve the destination value. Distinguish omission from a schema-supported explicit clear, zero or false. Keep the visible heading independent of SEO title. |
| A mapped field disappears or changes shape | Validate against the frozen layout and native field constraints before mutation. Preserve sibling fields, design controls, relations and shared assets. |
| An example value appears twice or is missing from the rendered main region | Keep field-list selection available. Do not guess a DOM node or highlight an unrelated card. |
| Shared component or imported media cannot be resolved uniquely | Identify the unresolved reference and require resolution. Preserve intentional shared references. Never substitute another asset by filename alone. |
| Page-specific assignment and content-type default both match | Use the explicit URL assignment. Distinct URL routes may share a NOVA type. Conflicting root destinations preserve the previously confirmed routing. |
| Native URL belongs to another object | Refuse takeover, including scheduled/private/published collisions. WordPress's narrow draft-slug exception checks one retained operation and leaves unrelated drafts intact. Prove equivalent identity on this CMS before enabling any exception. |
| A translation depends on an absent original | For a pinned URL family, wait without consuming the failure budget. Wake only matching dependencies when the original commits. Legacy jobs without family metadata take the ordinary retry path. |
| Selected term has no equivalent in the target language | Skip that term for that locale. An absent or ambiguous selected source slug, unavailable taxonomy, or missing assignment permission blocks the write. Keep categories distinct from tags. |
| New item versus update | Use configured author on creation. Preserve the existing author on updates. Check the execution user's native permissions independently. |
| Demo delivery or draft policy | Report the actual publication outcome and verify guest visibility separately. A saved native record alone cannot prove public publication. |
| Unsupported article HTML | WordPress dynamic layouts retain it with a warning by default or reject it under explicit review policy. A CMS lacking a lossless native representation needs a tested equivalent before enabling that layout. |
| Dynamic title also appears as opening H1 | When the saved rule is enabled, suppress only a matching text-only heading. Preserve different headings or headings with media and flag for review. |
| Pause | Recheck after 300 seconds and reset attempts. |
| Delivery fetch returns 404, 429, 5xx or transport failure | Retry with exponential backoff starting at 30 seconds, capped at 3600 seconds. Respect a longer Retry-After. Above 86400 seconds requires review. Attempt eight blocks. |
| Delivery fetch returns 401 or 403 | Suspend discovery and block for authentication or site eligibility, respectively. |
| Delivery fetch returns 409 or 412 | Block on remote identity conflict. |
| Delivery fetch returns 410 | Mark superseded. Retain the native plan, result and pending receipt bytes for audit. |
| Acknowledgement fails after a local commit | Reconcile the retained native operation, target and attempt. Resend the retained receipt when authorized. Never create a second page to repair a missing acknowledgement. |
| A newer delivery arrives during an ambiguous prior write | Confirm prior retirement and reconcile native ownership under the target lock before applying the successor. |
| Connection switches service or site | Isolate layouts, approvals, queues and history. Frozen deliveries keep their owning connection. Copying mappings requires an explicit choice and preserves conflicting destination defaults. |

## Source pointers

- [Worker and receipt recovery](https://github.com/InSpace-GEO/nova-wordpress-plugin/blob/75e9e1e41a0bd997f4f4d3c0412fdba570dd2d1b/modules/posting-service/includes/class-nova-bridge-suite-posting-worker.php)
- [Fixed taxonomy assignments](https://github.com/InSpace-GEO/nova-wordpress-plugin/blob/75e9e1e41a0bd997f4f4d3c0412fdba570dd2d1b/modules/api-mapping-context/includes/class-nova-wordpress-fixed-terms.php)
- [Scoped draft permalink handling](https://github.com/InSpace-GEO/nova-wordpress-plugin/blob/75e9e1e41a0bd997f4f4d3c0412fdba570dd2d1b/modules/posting-service/includes/class-nova-bridge-suite-draft-slug.php)
- [Layout, preview, ownership and locale behavior](https://github.com/InSpace-GEO/nova-wordpress-plugin/blob/75e9e1e41a0bd997f4f4d3c0412fdba570dd2d1b/README.md)
