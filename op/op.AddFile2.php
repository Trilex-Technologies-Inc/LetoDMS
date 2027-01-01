<?php
//    MyDMS. Document Management System
//    Copyright (C) 2010 Matteo Lucarelli
//
//    This program is free software; you can redistribute it and/or modify
//    it under the terms of the GNU General Public License as published by
//    the Free Software Foundation; either version 2 of the License, or
//    (at your option) any later version.
//
//    This program is distributed in the hope that it will be useful,
//    but WITHOUT ANY WARRANTY; without even the implied warranty of
//    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
//    GNU General Public License for more details.
//
//    You should have received a copy of the GNU General Public License
//    along with this program; if not, write to the Free Software
//    Foundation, Inc., 675 Mass Ave, Cambridge, MA 02139, USA.

include("../inc/inc.Settings.php");
include("../inc/inc.LogInit.php");
include("../inc/inc.Utils.php");
include("../inc/inc.ClassEmail.php");
include("../inc/inc.DBInit.php");
include("../inc/inc.Language.php");
include("../inc/inc.ClassUI.php");
include("../inc/inc.Authentication.php");

require_once("../inc/inc.ChunkedUpload.php");
if (!checkFormKey('addfile')) {
    letoDMSUploadError(getMLText('invalid_request_token'), 403);
}
if (!isset($_POST['documentid']) || !is_string($_POST['documentid']) ||
    !preg_match('/\A[1-9][0-9]*\z/D', $_POST['documentid']) ||
    filter_var($_POST['documentid'], FILTER_VALIDATE_INT) === false) {
    letoDMSUploadError(getMLText('invalid_doc_id'));
}
$documentid = (int) $_POST['documentid'];
$document = $dms->getDocument($documentid);
if (!is_object($document)) {
    letoDMSUploadError(getMLText('invalid_doc_id'));
}
if ($document->getAccessMode($user) < M_READWRITE) {
    letoDMSUploadError(getMLText('access_denied'), 403);
}
$folder = $document->getFolder();

$file_param_name = 'file';
$userfiletmp = letoDMSStageUpload($settings, 'addfile:' . $documentid);
if ($userfiletmp !== false) {
	$userfiletype = $_FILES[ $file_param_name ]["type"];
	$userfilename = $_FILES[ $file_param_name ]["name"];

	$name     = $_POST["name"];
	if(!$name)
		$name = $userfilename;
	$comment  = $_POST["comment"];

	$lastDotIndex = strrpos(basename($userfilename), ".");
	if (is_bool($lastDotIndex) && !$lastDotIndex)
		$fileType = ".";
	else
		$fileType = substr($userfilename, $lastDotIndex);

	$res = $document->addDocumentFile($name, $comment, $user, $userfiletmp,
																		basename($userfilename),$fileType, $userfiletype );

	unlink($userfiletmp);
	if (is_bool($res) && !$res) {
		(new UI($GLOBALS['theme'] ?? 'bootstrap'))->exitError(getMLText("folder_title", array("foldername" => $folder->getName())),getMLText("error_occured"));
	} else {
		$document->getNotifyList();
		// Send notification to subscribers.
		if($notifier) {
			$subject = "###SITENAME###: ".$document->getName()." - ".getMLText("new_file_email");
			$message = getMLText("new_file_email")."\r\n";
			$message .=
				getMLText("name").": ".$name."\r\n".
				getMLText("comment").": ".$comment."\r\n".
				getMLText("user").": ".$user->getFullName()." <". $user->getEmail() .">\r\n".
				"URL: ###URL_PREFIX###out/out.ViewDocument.php?documentid=".$document->getID()."\r\n";

			$subject=$subject;
			$message=$message;

			$notifier->toList($user, $document->_notifyList["users"], $subject, $message);
			foreach ($document->_notifyList["groups"] as $grp) {
				$notifier->toGroup($user, $grp, $subject, $message);
			}
		}
	}
	add_log_line("?name=".$name."&documentid=".$documentid);
}
