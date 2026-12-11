Note: please all validations rules apply in both frontend and backend logics.
and if you need to modify db fields please update in same table with proper
nameing convencation and don't take legacy fields.

#Lead Module:

1. Leads lists sorting rule

- If lead is not opened or updated by anyone it should be new and alwasy shown
  in first
- If new lead is not exist sort by follw up date nearest fist
- Make color wise differencate: Please check standards base on the status and
  try to implements all over color consistency base on brand

2. Create New Leads

- Crete new lead module add other options in origin
- We have a custom_fields questions answer fields, please add in the backend as
  well as a repatable field.
- If this comes from custom_fields from API or other souces shown in repatable
  fields and admin can able to update it.
