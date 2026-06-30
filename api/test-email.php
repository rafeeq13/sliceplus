<?php
$to = 'contact.restorise@gmail.com';
$subject = 'Test Email';
$message = 'This is a test email from Slice+';
$headers = 'From: noreply@sliceplus.ca' . "\r\n";
$result = mail($to, $subject, $message, $headers);
echo $result ? 'Mail sent!' : 'Mail failed!';
?>