-- Booking times 10:00 AM – 10:00 PM (panel revision). Adds missing hours, turns 9:00 AM off. Nothing is deleted.
UPDATE omg_staging.booking_time_slots SET status='inactive' WHERE slot_time='09:00:00';
INSERT INTO omg_staging.booking_time_slots(id,slot_time,period,default_capacity,status,display_order)
SELECT (SELECT COALESCE(MAX(id),0) FROM omg_staging.booking_time_slots) + row_number() OVER (ORDER BY v.t), v.t::time, v.p, 5, 'active', v.o FROM (VALUES ('12:00','PM',4),('20:00','PM',11),('21:00','PM',12),('22:00','PM',13)) v(t,p,o)
WHERE NOT EXISTS (SELECT 1 FROM omg_staging.booking_time_slots s WHERE s.slot_time=v.t::time);
UPDATE omg_staging.booking_time_slots SET display_order = CASE slot_time
  WHEN '10:00' THEN 1 WHEN '11:00' THEN 2 WHEN '12:00' THEN 3 WHEN '13:00' THEN 4 WHEN '14:00' THEN 5 WHEN '15:00' THEN 6
  WHEN '16:00' THEN 7 WHEN '17:00' THEN 8 WHEN '18:00' THEN 9 WHEN '19:00' THEN 10 WHEN '20:00' THEN 11 WHEN '21:00' THEN 12
  WHEN '22:00' THEN 13 ELSE display_order + 20 END;
