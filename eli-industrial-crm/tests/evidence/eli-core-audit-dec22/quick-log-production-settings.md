# Quick Log quota: production configuration check

The 150-log fixture used the following settings. Verify the environment visible to the CRM PHP process and the CRM configuration before enabling this checkpoint:

| Setting | Required value |
| --- | --- |
| `ELI_AI_DAILY_REQUEST_CAP` | `200` |
| `ELI_AI_USER_DAILY_REQUEST_CAP` | `25` |
| `ELI_AI_APPROVER_DAILY_REQUEST_CAP` | `150` |
| `ELI_AI_DAILY_SPEND_CAP` | `2.00` USD |
| `eliApproverId` (Espo CRM config) | Eli's actual Espo `User.id` string, exactly; not the login name or fixture ID |

The environment values can lower the code ceilings. An old `50` daily request cap or `0.50` daily spend cap also lowers Eli's Quick Log limit. With the settings above, regular Quick Log stays bounded at 25 user requests, 50 shared daily requests, and $0.50 daily, while Eli's Quick Log is bounded at 150 user requests and 200 shared daily requests. Earlier usage consumes shared capacity. The shared monthly spend ceiling remains $2.00; also check `ELI_AI_MONTHLY_SPEND_CAP` for a lower override and `ELI_AI_MONTHLY_REQUEST_CAP` for a reduced request budget.

The fixture proved 150 consecutive approver logs with simulated billed usage and no live provider calls. Production configuration was not read or changed.
