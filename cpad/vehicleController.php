<?php

// $stmt = $dbh->prepare("INSERT INTO paddle(paddlenumber,fk_auction,fk_customer,fk_admin) VALUES(?,?,?,?)");
//            $stmt->execute(array($Paddle,$aucid,$cid,$admin));
//            $lastID = $dbh->lastInsertId();

require_once 'clsVehicle.php';
require_once 'clsCommonBase.php';
require_once 'common/HTTP_Upload.php';
require_once 'Thumbnail.class.php';
require_once 'clsFrontVehicle.php';
require_once 'clsS3Storage.php';
require_once 'clsVehicleImage.php';


$myCon = new ControlPadDB;

$dbh = $myCon->dbh;

// The site now only prices in Rs, so there's nothing for the admin to pick -
// this resolves the one active price_type row server-side instead of
// depending on a form field (see the Price Type dropdown removed from
// vehicle_add.php/vehicle_edit.php/vehicle_sell.php).
function getDefaultPriceTypeId($dbh) {
    static $id = null;
    if ($id === null) {
        $row = $dbh->query("SELECT Id FROM price_type WHERE status = 1 ORDER BY Id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $id = $row ? (int) $row['Id'] : null;
    }
    return $id;
}

// A price box left empty arrives as '', which a database in strict mode refuses
// for a number column (HTTP 500 on save). 0 is what non-strict databases store.
function blankPriceToZero($price) {
    return $price === '' ? 0 : $price;
}

// The mileage unit is a disabled select on Add and not on the Edit form, so the
// browser does not send it. Null (shown as KM) is saved then, not an invalid ''.
function mileageUnitId($encryptedId) {
    $id = CommonBase::decrypt($encryptedId);
    return is_numeric($id) ? (int) $id : null;
}

// Every action this file handles below (add/edit/delete vehicle, image and
// document management, sale/customer assignment, internal search) is an
// admin-only mutation or admin-only internal lookup. This file is loaded
// unconditionally by public-facing pages (for the Vehicle/FrontVehicle
// classes and $dbh), so a hard authentication gate is required here -
// scoped to POST requests and the recognised admin-only GET actions only,
// so a normal anonymous page view (a GET request with none of these keys)
// is completely unaffected.
$isAdminOnlyRequest = ($_SERVER['REQUEST_METHOD'] === 'POST') || isset($_GET['carsale_search']);
if ($isAdminOnlyRequest) {
    CommonBase::IsAdminUser();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Too many/too large photos: PHP has already dropped the whole form, so
        // there is nothing to act on - say so instead of "Security Check Failed".
        $oversizedPost = VehicleImage::oversizedPostMessage();
        if ($oversizedPost !== null) {
            http_response_code(413);
            echo CommonBase::createMassageDiv('err', 'Upload Too Large', $oversizedPost
                    . '<br /><a href="javascript:history.back()">Go back</a>');
            exit;
        }
        CommonBase::requireValidCsrf();
    }
}

// These are rendered as raw, unescaped HTML by the admin pages that include
// this controller. Pre-declaring them means extract(..., EXTR_SKIP) below
// will never let a crafted query string / form field set them directly -
// they can only end up populated by this file's own trusted code further
// down (which builds them from CommonBase::createMassageDiv()/createnotify(),
// not from raw request input).
$shop_save_msg = null;
$pro_save_msg = null;
$del_msg = null;
$shop_del_msg = null;
$email_msg = null;
$errmsg = null;

extract($_POST, EXTR_SKIP);
extract($_GET, EXTR_SKIP);

// Unchecked checkboxes (so, ho, ac, ps, pw, pm, abs, tv, cd, dvd, alloy,
// airbag, r_camera, foglamp, sunroof, leather, wm, rw, sk, reg) are simply
// absent from $_POST - standard HTML form behavior, not a bug - and several
// other fields are only present on some of this file's request types. On
// PHP 8 that turns into a screenful of "Undefined variable" warnings on
// every submit (harmless to the actual save, but they were always there;
// PHP 8 just stopped staying quiet about it). `??=` fills each with null
// without ever overriding a value that WAS submitted.
$Stock ??= null;
$stock_no ??= null;
$vtype ??= null;
$Make ??= null;
$Model ??= null;
$Modeltxt ??= null;
$BodyType ??= null;
$Chasi ??= null;
$fk_engine_capacity ??= null;
$Transmission ??= null;
$FuelType ??= null;
$BaseColur ??= null;
$ActualColour ??= null;
$Grade ??= null;
$ym ??= null;
$km ??= null;
$Price ??= null;
$Category ??= null;
$reg ??= null;
$reg_num ??= null;
$so ??= null;
$so_price ??= null;
$ho ??= null;
$ac ??= null;
$ps ??= null;
$pw ??= null;
$pm ??= null;
$abs ??= null;
$tv ??= null;
$cd ??= null;
$dvd ??= null;
$alloy ??= null;
$airbag ??= null;
$r_camera ??= null;
$foglamp ??= null;
$sunroof ??= null;
$leather ??= null;
$wm ??= null;
$rw ??= null;
$sk ??= null;
$Options ??= null;
$ref ??= null;
$price_type ??= null;
$fk_mileage ??= null;
$sellp ??= null;
$img_id ??= null;
$imgt ??= null;
$customerId ??= null;
$sp ??= null;
$invprice ??= null;
$search ??= null;
$searchtext ??= null;
$con_uncon ??= null;
$carsale ??= null;
$key ??= null;
$chasi ??= null;
$id ??= null;
$std ??= null;
$ed ??= null;
$ref_cl ??= null;
$docId ??= null;
$name ??= null;
$Id ??= null;
$adId ??= null;
$editbtn ??= null;
$vid ??= null;
$viddel ??= null;
$ys ??= null;
$ye ??= null;


if (isset($_POST['carsale_addvehicle'])) {

//    var_dump(CommonBase::decrypt($Category));
$EngineCapacity = CommonBase::decrypt(${'fk_engine_capacity'});
    if (!is_numeric(CommonBase::decrypt($vtype)) ||
            $Stock == null ||
            $Make == null ||
            $vtype == null ||
            $Model == null ||
            $BodyType == null ||
            $Chasi == null ||
            $EngineCapacity == null ||
            ($EngineCapacity != null && !is_numeric($EngineCapacity)) ||
            $Transmission == null ||
            $FuelType == null ||
            $BaseColur == null ||
            $ym == null ||
            $km == null ||
            $Category == null ||
            ($km != null && !is_numeric($km)) ||
          
            ($reg == "1" && $reg_num == null)
    ) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Invalid Fields !", $massage = '', 100);
 
    } elseif (($so == 1 && $so_price == null)) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Please Add Special Offer Amount !", $massage = '', 100);
    } elseif (($so == null && $so_price != null)) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Please Add Special Offer Tick !", $massage = '', 100);
    } elseif (($stockNoError = Vehicle::getStockNoError($stock_no)) !== null) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Check the Stock ID No", $massage = $stockNoError, 100);
    } else {
        $allfiles = $allfiles ?? array();
        $img1 = $allfiles[0] ?? "na.jpg";
        $img2 = $allfiles[1] ?? "na.jpg";
        $img3 = $allfiles[2] ?? "na.jpg";
        $img4 = $allfiles[3] ?? "na.jpg";
        $imgp = "admincontent/vimg/";
        $keywd =
                Vehicle::getname(CommonBase::decrypt($vtype), "type") . ", " .
                Vehicle::getname(CommonBase::decrypt($Make), "make") . ", " .
                Vehicle::getname(CommonBase::decrypt($Model), "model") . ", " .
                Vehicle::getname(CommonBase::decrypt($BodyType), "body_type") . " ," .
                Vehicle::getname(CommonBase::decrypt($Transmission), "transmission") . ", " .
                Vehicle::getname(CommonBase::decrypt($BaseColur), "colour") . " ";

        $quary = "INSERT INTO advert (fk_carsales,fk_stock,fk_type, fk_make, fk_model, modeltxt, 
            fk_body_type, chasi, fk_engine_capacity, fk_transmission, fk_fuel, hybrid, fk_color, acolor, grade, 
            yearmonth, mileage, price, highestoffer, ac, ps, pw, pm, `abs`, tv, cd, dvd, aw, airbag, 
            r_camera, foglamp, sunroof, leather, winkermirror, rearwiper, skey, other_op, imgpath, 
            image1, image2, image3, image4, available, active, status, addu, addt, search,`ref` , fk_category,registed_number,fk_price_type,special_offer,special_offer_price,fk_mileage,stock_no)
            VALUES (?,?,?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, ?, ?,? ,?,?,?,?,?,?,?,?)";
        $stmt = $dbh->prepare($quary);

        $done = $stmt->execute(array(
            0,
            CommonBase::decrypt($Stock),
            CommonBase::decrypt($vtype),
            CommonBase::decrypt($Make),
            CommonBase::decrypt($Model),
            $Modeltxt,
            CommonBase::decrypt($BodyType),
            $Chasi,
            $EngineCapacity,
            CommonBase::decrypt($Transmission),
            CommonBase::decrypt($FuelType),
            0,
            CommonBase::decrypt($BaseColur),
            $ActualColour,
            $Grade,
            $ym,
            $km,
            blankPriceToZero($Price),
            CommonBase::chktoDB($ho),
            CommonBase::chktoDB($ac),
            CommonBase::chktoDB($ps),
            CommonBase::chktoDB($pw),
            CommonBase::chktoDB($pm),
            CommonBase::chktoDB($abs),
            CommonBase::chktoDB($tv),
            CommonBase::chktoDB($cd),
            CommonBase::chktoDB($dvd),
            CommonBase::chktoDB($alloy),
            CommonBase::chktoDB($airbag),
            CommonBase::chktoDB($r_camera),
            CommonBase::chktoDB($foglamp),
            CommonBase::chktoDB($sunroof),
            CommonBase::chktoDB($leather),
            CommonBase::chktoDB($wm),
            CommonBase::chktoDB($rw),
            CommonBase::chktoDB($sk),
            $Options,
            $imgp,
            $img1,
            $img2,
            $img3,
            $img4,
            CommonBase::IsAdminUser()['Id'],
            CommonBase::getcurrenttime(),
            $keywd,
            $ref,
            CommonBase::decrypt($Category),
            $reg_num,
            getDefaultPriceTypeId($dbh),
            $so,
            blankPriceToZero($so_price),
            mileageUnitId($fk_mileage),
            Vehicle::normalizeStockNo($stock_no),
        ));
        // var_dump($done);exit;
        if ($done) {
            $last_id = $dbh->lastInsertId();
            $pro_save_msg =
                    CommonBase::createMassageDiv(
                            $type = 'suc', $headding = "Vehicle Added", $massage = 'Please Add Images for Vehicle', 100);
        }
    }
}

if (isset($_POST['v_save_image'])) {

    $last_id = CommonBase::decrypt($adId);

    if (is_numeric($last_id)) {
        // Only images whose thumbnail and full-size file really exist come back
        // in 'saved', so a row can never point at a missing file.
        $imageResult = VehicleImage::processUploads(1140, 660);
        $imageErrors = $imageResult['errors'];
        $imageCount = 0;
        $stmt = $dbh->prepare("Insert into advert_images(fk_advert,image_name,mpath,tpath,`_status`) VALUES(?,?,?,?,1)");
        foreach ($imageResult['saved'] as $image) {
            try {
                $done = $stmt->execute(array($last_id, $image['name'], $image['mpath'], $image['tpath']));
            } catch (PDOException $e) {
                error_log('Vehicle image row not saved: ' . $e->getMessage());
                $done = false;
            }
            if ($done) {
                $imageCount++;
            } else {
                VehicleImage::deleteFiles($image);
                $imageErrors[] = $image['label'] . ': could not be saved to the database.';
            }
        }

        if ($imageCount > 0) {
            $shop_save_msg = CommonBase::createMassageDiv(
                            $type = 'suc', $headding = 'Successfully added', $massage = $imageCount . ($imageCount == 1 ? ' image' : ' images') . ' saved.', 0);
        }
        if (!empty($imageErrors)) {
            // Stay on the image form so the rejected photos can be retried.
            $shop_save_msg .= CommonBase::createMassageDiv(
                            $type = 'err', $headding = ($imageCount > 0) ? 'Some Images Were Not Saved' : 'Image Not Saved',
                            $massage = VehicleImage::errorHtml($imageErrors), 0);
        } elseif (!isset($editbtn)) {
            // Session flash, not the URL - see CommonBase::encrypt()
            // for why a query-string-carried "encrypted" HTML blob
            // is forgeable and must never be trusted as safe markup.
            $_SESSION['_flash_shop_save_msg'] = $shop_save_msg;
            CommonBase::SendRedirect("vehicle_add.php");
        }
    } else {
        $shop_save_msg = CommonBase::createMassageDiv(
                        $type = 'err', $headding = 'Image Not Saved', $massage = 'The vehicle could not be identified. Open it from Vehicle Manager and add the images there.', 0);
    }
}

if (isset($_POST['carsale_editvehicle'])) {
    $vid_d = CommonBase::decrypt($vid);
    // Was only ever computed in the Add Vehicle block above, never here -
    // every edit-save hit "$EngineCapacity == null" in the validation below
    // and failed with "Invalid Fields !" regardless of what was actually
    // submitted, since the variable was always undefined on this code path.
    $EngineCapacity = CommonBase::decrypt($fk_engine_capacity);
    if (!is_numeric(CommonBase::decrypt($vtype)) ||
            !is_numeric($vid_d) ||
            $Stock == null ||
            $Make == null ||
            $vtype == null ||
            $Model == null ||
            $BodyType == null ||
            $Chasi == null ||
            $EngineCapacity == null ||
            ($EngineCapacity != null && !is_numeric($EngineCapacity)) ||
            $Transmission == null ||
            $FuelType == null ||
            $BaseColur == null ||
            $ym == null ||
            $km == null ||
            ($km != null && !is_numeric($km)) ||
            ($ho != "1" && $Price == null) ||
            ($reg == "1" && $reg_num == null)
    ) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Invalid Fields !", $massage = '', 100);
//    } elseif (!is_numeric($ref) || Vehicle::isRefAvailableEdit($ref, $vid_d)) {
//        echo CommonBase::jsAlert("invalid Referance !");
    } elseif (($so == 1 && $so_price == null)) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Please Add Special Offer Amount !", $massage = '', 100);
    } elseif (($so == null && $so_price != null)) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Please Add Special Offer Tick !", $massage = '', 100);
    } elseif (($stockNoError = Vehicle::getStockNoError($stock_no, $vid_d)) !== null) {
        $pro_save_msg =
                CommonBase::createMassageDiv(
                        $type = 'err', $headding = "Check the Stock ID No", $massage = $stockNoError, 100);
    } else {
        // A form without the field (e.g. a page left open since before it
        // existed) must not wipe the saved number.
        $stockNoToSave = isset($_POST['stock_no']) ?
                Vehicle::normalizeStockNo($stock_no) :
                (Vehicle::getVehicle($vid_d)['stock_no'] ?? null);

//        $useradd = CommonBase::getcarsaleIdforadd();
//        if ($utype == "admin") {
//            $useradd = CommonBase::getAdminIdforadd();
//        }
        if ($Price > 0) {
            $ho = 0;
        }

        $keywd =
                Vehicle::getname(CommonBase::decrypt($vtype), "type") . ", " .
                Vehicle::getname(CommonBase::decrypt($Make), "make") . ", " .
                Vehicle::getname(CommonBase::decrypt($Model), "model") . ", " .
                Vehicle::getname(CommonBase::decrypt($BodyType), "body_type") . " ," .
                Vehicle::getname(CommonBase::decrypt($Transmission), "transmission") . ", " .
                Vehicle::getname(CommonBase::decrypt($BaseColur), "colour") . " ";

        $quary = "update advert set fk_carsales=?, fk_stock=?,fk_type=?, fk_make=?, fk_model=?, modeltxt=?, 
            fk_body_type=?, chasi=?, fk_engine_capacity=?, fk_transmission=?, fk_fuel=?, hybrid=?, fk_color=?, acolor=?, grade=?, 
            yearmonth=?, mileage=?, price=?, highestoffer=?, ac=?, ps=?, pw=?, pm=?, `abs`=?, tv=?, cd=?, dvd=?, aw=?, airbag=?, 
            r_camera=?, foglamp=?, sunroof=?, leather=?, winkermirror=?, rearwiper=?, skey=?, other_op=?,  
            updateu=?, updatet=?, search=? , `ref` = ?,    fk_category= ?, registed_number= ?,fk_price_type = ?,
            special_offer=?,special_offer_price=?,fk_mileage=COALESCE(?, fk_mileage),stock_no=?
            Where `Id` = ?";

        $stmt = $dbh->prepare($quary);

        $done = $stmt->execute(array(
            0,
            CommonBase::decrypt($Stock),
            CommonBase::decrypt($vtype),
            CommonBase::decrypt($Make),
            CommonBase::decrypt($Model),
            $Modeltxt,
            CommonBase::decrypt($BodyType),
            $Chasi,
            $EngineCapacity,
            CommonBase::decrypt($Transmission),
            CommonBase::decrypt($FuelType),
            0,
            CommonBase::decrypt($BaseColur),
            $ActualColour,
            $Grade,
            $ym,
            $km,
            blankPriceToZero($Price),
            CommonBase::chktoDB($ho),
            CommonBase::chktoDB($ac),
            CommonBase::chktoDB($ps),
            CommonBase::chktoDB($pw),
            CommonBase::chktoDB($pm),
            CommonBase::chktoDB($abs),
            CommonBase::chktoDB($tv),
            CommonBase::chktoDB($cd),
            CommonBase::chktoDB($dvd),
            CommonBase::chktoDB($alloy),
            CommonBase::chktoDB($airbag),
            CommonBase::chktoDB($r_camera),
            CommonBase::chktoDB($foglamp),
            CommonBase::chktoDB($sunroof),
            CommonBase::chktoDB($leather),
            CommonBase::chktoDB($wm),
            CommonBase::chktoDB($rw),
            CommonBase::chktoDB($sk),
            $Options,
            CommonBase::IsAdminUser()['Id'],
            CommonBase::getcurrenttime(),
            $keywd,
            $ref,
            CommonBase::decrypt($Category),
            $reg_num,
            getDefaultPriceTypeId($dbh),
            $so,
            blankPriceToZero($so_price),
            mileageUnitId($fk_mileage),
            $stockNoToSave,
            $vid_d
        ));
        if ($done) {
            $shop_save_msg = CommonBase::createMassageDiv(
                            $type = 'suc', $headding = 'Successfully Updated', $massage = 'Advert Updated successfully ', 0);
        }
    }
    // The edit and sell popups only print $shop_save_msg, so the errors set
    // above were never shown and a rejected save looked like nothing happened.
    if ($pro_save_msg !== null) {
        $shop_save_msg = $pro_save_msg;
    }
}

if (isset($_POST['del_adv'])) {
    $id = CommonBase::decrypt($row_id);
    if (is_numeric($id)) {
        $stmt = $dbh->prepare("update advert set `status`= 0,delu=?,delt=? WHERE `Id` = ? ");
        $done = $stmt->execute(array(CommonBase::IsAdminUser()['Id'], CommonBase::getcurrenttime(), $id));
        $img_arr = Vehicle::getAllimages($id);

        foreach ($img_arr as $value) {
            $prv_image = Vehicle::getImageById($value['Id']);
            CommonBase::deleteStoredFile($prv_image['tpath'] . $prv_image['image_name']);
            CommonBase::deleteStoredFile($prv_image['mpath'] . $prv_image['image_name']);
        }
        $stmt = $dbh->prepare("DELETE FROM advert_images WHERE fk_advert = ? ");
        $done = $stmt->execute(array($id));
        $shop_del_msg = CommonBase:: createnotify($type = 'error', $headding = 'Deleted Successfully !', $massage = '', $hide = 'true');

        if ($done) {
            $_SESSION['_flash_del_msg'] = $shop_del_msg;
            CommonBase::SendRedirect("vehicle_manager.php");
        }
    }
}

if (isset($_POST['DelImg'])) {
    $id = CommonBase::decrypt($Id);
    if (is_numeric($id)) {
        $prv_image = Vehicle::getImageById($id);
        $stmt = $dbh->prepare("DELETE FROM advert_images WHERE `Id` = ? ");
        $done = $stmt->execute(array($id));
        if ($done) {
            CommonBase::deleteStoredFile($prv_image['tpath'] . $prv_image['image_name']);
            CommonBase::deleteStoredFile($prv_image['mpath'] . $prv_image['image_name']);
            $shop_save_msg = CommonBase::createMassageDiv(
                            $type = 'suc', $headding = 'Successfully Deleted', $massage = 'Advert Image deleted successfully ', 0);
        }
    }
}

if (isset($_POST['updateImage'])) {

    $id = CommonBase::decrypt($Id);

    $prv_image = is_numeric($id) ? Vehicle::getImageById($id) : null;
    if (empty($prv_image)) {
        $imageErrors = array('This image no longer exists. Refresh the page and try again.');
    } else {
        $imageResult = VehicleImage::processUploads(800, 600);
        $imageErrors = $imageResult['errors'];
        foreach ($imageResult['saved'] as $key => $image) {
            $done = false;
            if ($key === 0) { // one row can hold one image
                try {
                    $stmt = $dbh->prepare("Update advert_images SET image_name=? , mpath=?  ,tpath=? , `_status`=1 WHERE `Id` = ?  ");
                    $done = $stmt->execute(array($image['name'], $image['mpath'], $image['tpath'], $id));
                } catch (PDOException $e) {
                    error_log('Vehicle image row not updated: ' . $e->getMessage());
                }
            }
            if ($done) {
                // The old files go only after the row points at the new ones.
                VehicleImage::deleteFiles($prv_image);
                $shop_save_msg = CommonBase::createMassageDiv(
                                $type = 'suc', $headding = 'Successfully Changed', $massage = 'Advert Image Changed successfully ', 0);
            } else {
                VehicleImage::deleteFiles($image);
                $imageErrors[] = $image['label'] . ': could not be saved.';
            }
        }
    }
    if (!empty($imageErrors)) {
        $shop_save_msg .= CommonBase::createMassageDiv(
                        $type = 'err', $headding = 'Image Not Changed', $massage = VehicleImage::errorHtml($imageErrors), 0);
    }
}

if (isset($_POST['carsale_Sell'])) {

    $id = CommonBase::decrypt($_GET['vid']);
    // The form's own validation accepts "8,250,000", so accept it here too.
    $sellp = is_string($sellp) ? trim($sellp) : '';
    $sellPrice = preg_match('/^(\d+|\d{1,3}(,\d{3})+)(\.\d{1,2})?$/', $sellp) ? (float) str_replace(',', '', $sellp) : 0;
    if ($sellPrice <= 0) {
        $shop_save_msg = CommonBase::createMassageDiv(
                        $type = 'err', $headding = 'Vehicle Not Marked as Sold', $massage = 'Please enter a selling price greater than zero, using numbers only (for example 8250000 or 8,250,000).', 0);
    } elseif ($sellPrice > 99999999.99) { // selling_price is double(10,2)
        $shop_save_msg = CommonBase::createMassageDiv(
                        $type = 'err', $headding = 'Vehicle Not Marked as Sold', $massage = 'The selling price is too large. The highest price that can be saved is 99,999,999.99.', 0);
    } elseif (is_numeric($id)) {
        $stmt = $dbh->prepare("UPDATE advert set flow = 2 , selling_price = ? WHERE `Id`=? ");
        $done = $stmt->execute(array($sellPrice,$id));
        if ($done) {
               $shop_save_msg = CommonBase::createMassageDiv(
                            $type = 'suc', $headding = 'Successfully Updated', $massage = 'Selling price added successfully ', 0);
        }
    }
}

if (isset($_POST['carsale_Sell_remove'])) {

    $id = CommonBase::decrypt($_GET['vid']);
    if (
            is_numeric($id)  
         
    ) {
        $stmt = $dbh->prepare("UPDATE advert set flow = 1  WHERE `Id`=? ");
        $done = $stmt->execute(array($id));
        if ($done) {
               $shop_save_msg = CommonBase::createMassageDiv(
                            $type = 'suc', $headding = 'Sale Removed', $massage = 'The vehicle is back in stock as unsold ', 0);
        }
    }
}


if (isset($_POST['remove_other_img'])) {
    $vid_d = CommonBase::decrypt($img_id);
    if (!is_numeric($vid_d)
    ) {
        echo CommonBase::jsAlert("invalid Fields !");
    } else {
        $v = Vehicle::getOtherImgeById($vid_d);
        $p_imgp = $v['image_path'];
        $image = $v['image_name'];
        $img = $allfiles[0] ?? "na.jpg";
        $quary = "update extra_images set `_status` = 0 WHERE `Id`= ?";

        $del_imgurl = "../" . $p_imgp . $image;
        $stmt = $dbh->prepare($quary);
        $done = $stmt->execute(array($vid_d));
        if ($done) {
            if ($image != "na.jpg") {
                unlink($del_imgurl);
            }
            echo CommonBase::jsAlert("Image Removed.");
            echo CommonBase::gotopage(CommonBase::full_SiteUrl() . "#tabs-2");
        }
    }
}
if (isset($_POST['changimages_other'])) {
    $upload = new http_upload('en');
    $file = $upload->getFiles();
    $allfiles = array();
    $fcount = FALSE;
    foreach ($file as $currentFile) {
        $t = array("jpg", "png", "gif", "webp", "JPG", "JPEG");
        //$currentFile->_chmod
        $currentFile->setValidExtensions($t, $mode = 'accept');
        if (PEAR::isError($currentFile)) {
            //error of file
        } elseif ($currentFile->isValid()) {
            $currentFile->setName('real');
            //   $final_dir = $this->getDir($posision_cr);

            $dest_dir = '../admincontent/vimg/';
            if (@!is_dir($dest_dir)) {
                mkdir($dest_dir);
            }
            $dest_name = $currentFile->moveTo($dest_dir);
            if (PEAR::isError($dest_name)) {
                //  $this->setError($dest_name->getMessage());
                var_dump($dest_name->getMessage());
            } else {
                $realname = $currentFile->getProp('real');
                $imgfullPath = $dest_dir . $dest_name;
                array_push($allfiles, $dest_name);
                $fcount = true;
            }
        } else {
            //no file
        }
    }

    $vid_d = CommonBase::decrypt($img_id);
    if (!is_numeric($vid_d) ||
            ($allfiles[0] ?? null) == null
    ) {
        echo CommonBase::jsAlert("invalid Fields !");
    } else {
        $v = Vehicle::getOtherImgeById($vid_d);
        $p_imgp = $v['image_path'];
        $image = $v['image_name'];
        $img = $allfiles[0] ?? "na.jpg";
        $quary = "update extra_images set image_name = ? WHERE `Id`= ?";
        $del_imgurl = "../" . $p_imgp . $image;
        $stmt = $dbh->prepare($quary);
        $done = $stmt->execute(array($img, $vid_d));
        if ($done) {
            if ($image != "na.jpg") {
                unlink($del_imgurl);
            }
            echo CommonBase::jsAlert("Image Changed.");
            echo CommonBase::gotopage(CommonBase::full_SiteUrl() . "#tabs-2");
        }
    }
}
if (isset($_POST['add_otherImages'])) {

    $upload = new http_upload('en');
    $file = $upload->getFiles();
    $allfiles = array();
    $fcount = FALSE;
    foreach ($file as $currentFile) {
        $t = array("jpg", "jpeg", "webp", "JPG", "JPEG");
        //$currentFile->_chmod
        $currentFile->setValidExtensions($t, $mode = 'accept');
        if (PEAR::isError($currentFile)) {
            //error of file
        } elseif ($currentFile->isValid()) {
            $currentFile->setName('real');
            //   $final_dir = $this->getDir($posision_cr);

            $dest_dir = '../admincontent/vimg/';
            if (@!is_dir($dest_dir)) {
                mkdir($dest_dir);
            }
            $dest_name = $currentFile->moveTo($dest_dir);
            if (PEAR::isError($dest_name)) {
                //  $this->setError($dest_name->getMessage());
                var_dump($dest_name->getMessage());
            } else {
                $realname = $currentFile->getProp('real');
                $imgfullPath = $dest_dir . $dest_name;
                array_push($allfiles, $dest_name);
                $fcount = true;
            }
        } else {
            //no file
        }
    }

    $vid_d = CommonBase::decrypt($vid);
    if (!is_numeric($vid_d) ||
            ($allfiles[0] ?? null) == null
    ) {
        echo CommonBase::jsAlert("No Image Selected !");
    } else {

        $img = $allfiles[0] ?? "na.jpg";
        $quary = "insert into extra_images(image_name,`_status`,fk_advert) VALUES(?,1,?)";
        $stmt = $dbh->prepare($quary);
        foreach ($allfiles as $file) {
            $done = $stmt->execute(array($file, $vid_d));
        }
        if ($done) {
            echo CommonBase::jsAlert("Image Added.");

            echo (CommonBase::getCurrentPage('onlypage') == 'edit_vehicle.php') ? CommonBase::gotopage(CommonBase::full_SiteUrl() . "#tabs-1") : CommonBase::gotopage(CommonBase::getCurrentPage());
        }
    }
}





if (isset($_POST['confirmPayment'])) {

    $vdetails = Vehicle::getVehicle(CommonBase::decrypt($vid));

    if (
            ($vid == NULL && !is_numeric(CommonBase::decrypt($vid)))
    ) {
        echo CommonBase::jsAlert("Invalid Entry !");
    } else {
//        var_dump($con_uncon."-update advert set balance_paid = '1'  WHERE `Id` = ? ".$vid);
//        exit();
        $time = CommonBase::getcurrenttime();
        $id = CommonBase::getcarsaleId();
        if ($con_uncon == "CONFIRM") {
            $stmt = $dbh->prepare(" update advert set balance_paid = '1'  WHERE `Id` = ?");
        }
        if ($con_uncon == "UNCONFIRM") {
            $stmt = $dbh->prepare(" update advert set balance_paid = '0'  WHERE `Id` = ?");
        }
        $done = $stmt->execute(array($vdetails['Id']));
        if ($done) {
            echo CommonBase::jsAlert("Payment Details Updated Susesfully");
            echo CommonBase::refreshMother("customer_search.php?&search=$search&searchtext=$searchtext");
            echo CommonBase::closeWindow();
        }
    }
}
if (isset($_POST['carsale_getVehicle'])) {

    if (!is_numeric($ref_cl)) {
        echo CommonBase::jsAlert("invalid Ref Please Add Ref !");
    } else {
        $veh = Vehicle::getVehicle_cl($ref_cl);
        // var_dump($veh);
    }
}
if (isset($_POST['r_doc'])) {

    $id = CommonBase::decrypt($docId);
    if (!is_numeric($id)) {
        echo CommonBase::jsAlert("invalid Fields !");
    } else {
        $stmt = $dbh->prepare("update documents set `_status` = '0' WHERE `Id` = ?");
        $done = $stmt->execute(array($id));
        if ($done) {
            $doc = Vehicle::getDocumentByID($id);
            unlink('../admincontent/uploded_docs/' . $doc['filename']);
            echo CommonBase::jsAlert("File Removed");
            echo CommonBase::gotopage(CommonBase::full_SiteUrl());
        }
    }
}
if (isset($_POST['adddoc'])) {
    $upload = new http_upload('en');
    $file = $upload->getFiles();
    $allfiles = array();
    $fcount = FALSE;
    foreach ($file as $currentFile) {
        $t = array("jpg", "png", "gif", "webp", "zip", "doc", "docx", "xls", "xlsx", "pdf", "xps");
        //$currentFile->_chmod
        $currentFile->setValidExtensions($t, $mode = 'accept');
        if (PEAR::isError($currentFile)) {
            // echo CommonBase::jsAlert(PEAR::isError($currentFile));
            //error of file
        } elseif ($currentFile->isValid()) {
            $currentFile->setName('real');
            //   $final_dir = $this->getDir($posision_cr);

            $dest_dir = '../admincontent/uploded_docs/';
            if (@!is_dir($dest_dir)) {
                mkdir($dest_dir);
            }
            $dest_name = $currentFile->moveTo($dest_dir);
            if (PEAR::isError($dest_name)) {
                //  $this->setError($dest_name->getMessage());
                var_dump($dest_name->getMessage());
            } else {
                $realname = $currentFile->getProp('real');
                $imgfullPath = $dest_dir . $dest_name;
                array_push($allfiles, $dest_name);
                $fcount = true;
            }
        } else {
            //no file
        }
    }

    if ($fcount) {
        $vid_d = CommonBase::decrypt($vid);
        if (!is_numeric($vid_d) ||
                $name == "" ||
                ($allfiles[0] ?? null) == null
        ) {
            echo CommonBase::jsAlert("invalid Fields !");
        } else {
            $time = CommonBase::getcurrenttime();
            $id = CommonBase::getcarsaleId();
            $stmt = $dbh->prepare("Insert into documents(fk_advert,`name`, filepath,filename,`_status`,addu,addt ) VALUES(?,?,?,?,1,?,? )");
            $done = $stmt->execute(array($vid_d, $name, "admincontent/uploded_docs/", $allfiles[0], $id, $time));
            if ($done) {
                echo CommonBase::jsAlert("File Added ");
                echo CommonBase::gotopage(CommonBase::full_SiteUrl());
            }
        }
    }
}
if (isset($_POST['changecustomer'])) {
    $vdetails = Vehicle::getVehicle(CommonBase::decrypt($vid));
    $pp = $vdetails['purchase_price'];
    if (
            ($customerId == NULL && !is_numeric(CommonBase::decrypt($customerId)) ) ||
            ($vid == NULL && !is_numeric(CommonBase::decrypt($vid)) ) ||
            ($sp == NULL && !is_numeric($sp) ) || $sp <= 0 ||
            ($invprice == NULL && !is_numeric($invprice) ) || $invprice <= 0
    ) {
        echo CommonBase::jsAlert("Invalid Entry !");
    } elseif (FALSE) {
        echo CommonBase::jsAlert("Selling Price cannot be lower than purchase price !");
    } else {
        $time = CommonBase::getcurrenttime();
        $id = CommonBase::getcarsaleId();
        $stmt = $dbh->prepare(" update advert set flow = '2' ,fk_customer = ? ,selling_price=?,invoice_price=?,fk_admin_customeradded=?,fk_admin_customeraddedtime=? WHERE `Id` = ?");
        $done = $stmt->execute(array(CommonBase::decrypt($customerId), $sp, $invprice, $id, $time, CommonBase::decrypt($vid)));
        if ($done) {
            echo CommonBase::jsAlert("Customer Change Susesfully");
            echo CommonBase::refreshMother("customer_search.php?&search=$search&searchtext=$searchtext");
            echo CommonBase::closeWindow();
        }
    }
}
if (isset($_POST['r_cus'])) {
    $vdetails = Vehicle::getVehicle(CommonBase::decrypt($vid));
    $pp = $vdetails['purchase_price'];
    if (
            ($vid == NULL && !is_numeric(CommonBase::decrypt($vid)))
    ) {
        echo CommonBase::jsAlert("Invalid Entry !");
    } else {
        $time = CommonBase::getcurrenttime();
        $id = CommonBase::getcarsaleId();

        $stmt = $dbh->prepare(" update advert set flow = '1' ,fk_customer = NULL WHERE `Id` = ?");
        $done = $stmt->execute(array(CommonBase::decrypt($vid)));
        if ($done) {
            echo CommonBase::jsAlert("Customer Removed Susesfully");
            echo CommonBase::refreshMother("customer_search.php?&search=$search&searchtext=$searchtext");
            echo CommonBase::closeWindow();
        }
    }
}
if (isset($_POST['addcustomer'])) {

    $vdetails = Vehicle::getVehicle(CommonBase::decrypt($vid));

    $pp = $vdetails['purchase_price'];
    if (
            ($customerId == NULL && !is_numeric(CommonBase::decrypt($customerId)) ) ||
            ($vid == NULL && !is_numeric(CommonBase::decrypt($vid)) ) ||
            ($sp == NULL && !is_numeric($sp) ) || $sp <= 0 ||
            ($invprice == NULL && !is_numeric($invprice) ) || $invprice <= 0
    ) {
        echo CommonBase::jsAlert("Invalid Entry !");
    } elseif (FALSE) {
        echo CommonBase::jsAlert("Selling Price cannot be lower than purchase price !");
    } else {
        $time = CommonBase::getcurrenttime();
        $id = CommonBase::getcarsaleId();
        $stmt = $dbh->prepare(" update advert set flow = '2' ,fk_customer = ? ,selling_price=?,invoice_price=?,fk_admin_customeradded=?,fk_admin_customeraddedtime=? WHERE `Id` = ?");
        $done = $stmt->execute(array(CommonBase::decrypt($customerId), $sp, $invprice, $id, $time, CommonBase::decrypt($vid)));
        if ($done) {
            echo CommonBase::jsAlert("Added ");
            echo CommonBase::refreshMotherwithout();
            echo CommonBase::closeWindow();
        }
    }
}
if (isset($_POST['sold']) || isset($_POST['unsold'])) {

    if ($viddel != NULL) {
        $q = "";
        $smsg = "";
        $delid = CommonBase::decrypt($viddel);
        if (is_numeric($delid)) {
            $myCon = new ControlPadDB;
            $dbh = $myCon->dbh;
            if (false) {
                echo CommonBase::jsAlert("Cannot Remove Vehicle Payment Added !");
            } else {
                $time = CommonBase::getcurrenttime();
                $uId = CommonBase::getcarsaleIdforadd();
                if (isset($_POST['sold'])) {
                    $q = "UPDATE advert SET available = 0 WHERE `Id` = ?";
                    $smsg = "Vehicle Status Changed to Sold";
                }
                if (isset($_POST['unsold'])) {
                    $q = "UPDATE advert SET available = 1 WHERE `Id` = ?";
                    $smsg = "Vehicle Status Changed to Unsold";
                }
                $stmt = $dbh->prepare($q);
                $stmt->execute(array($delid));
                echo CommonBase::jsAlert($smsg);
            }
        }
    }
}
if (isset($_POST['vdel'])) {

    if ($viddel != NULL) {

        $delid = CommonBase::decrypt($viddel);
        if (is_numeric($delid)) {
            $myCon = new ControlPadDB;
            $dbh = $myCon->dbh;
            if (false) {
                echo CommonBase::jsAlert("Cannot Remove Vehicle Payment Added !");
            } else {
                $vehicle = Vehicle::getVehicle($delid);
                $time = CommonBase::getcurrenttime();
                $uId = CommonBase::getcarsaleIdforadd();
                $stmt = $dbh->prepare("UPDATE advert SET status = 0, delu = ? , delt=? WHERE `Id` = ?");

                if ($stmt->execute(array($uId, $time, $delid))) {
                    $img1 = $vehicle['image1'];
                    $img2 = $vehicle['image2'];
                    $img3 = $vehicle['image3'];
                    $img4 = $vehicle['image4'];
                    $p_imgp = $vehicle['imgpath'];
                    if ($img1 != "na.jpg") {
                        unlink("../" . $p_imgp . $img1);
                        unlink("../" . "images/vthumbs/" . $img1);
                    }
                    if ($img2 != "na.jpg") {
                        unlink("../" . $p_imgp . $img2);
                    }
                    if ($img3 != "na.jpg") {
                        unlink("../" . $p_imgp . $img3);
                    }
                    if ($img4 != "na.jpg") {
                        unlink("../" . $p_imgp . $img4);
                    }
                    echo CommonBase::jsAlert("Vehicle Deleted");
                }
            }
        }
    }
}
if (isset($_POST['changimages'])) {
    $upload = new http_upload('en');
    $file = $upload->getFiles();
    $allfiles = array();
    $fcount = FALSE;
    foreach ($file as $currentFile) {
        $t = array("jpg", "png", "gif", "webp", "JPG", "JPEG");
        //$currentFile->_chmod
        $currentFile->setValidExtensions($t, $mode = 'accept');
        if (PEAR::isError($currentFile)) {
            //error of file
        } elseif ($currentFile->isValid()) {
            $currentFile->setName('real');
            //   $final_dir = $this->getDir($posision_cr);

            $dest_dir = '../admincontent/vimg/';
            if (@!is_dir($dest_dir)) {
                mkdir($dest_dir);
            }
            $dest_name = $currentFile->moveTo($dest_dir);
            if (PEAR::isError($dest_name)) {
                //  $this->setError($dest_name->getMessage());
                var_dump($dest_name->getMessage());
            } else {
                $realname = $currentFile->getProp('real');
                $imgfullPath = $dest_dir . $dest_name;
                array_push($allfiles, $dest_name);
                $fcount = true;
            }
        } else {
            //no file
        }
    }

    $vid_d = CommonBase::decrypt($vid);
    if (!is_numeric($vid_d) ||
            $imgt == null ||
            ($allfiles[0] ?? null) == null
    ) {
        echo CommonBase::jsAlert("invalid Fields !");
    } else {
        $v = Vehicle::getVehicle($vid_d);
        $p_imgp = $v['imgpath'];
        $p_image = "";
        $img = $allfiles[0] ?? "na.jpg";
        $quary = "";
        if ($imgt == 1) {
            $quary = "update advert set image1 =? WHERE `Id`= ?";
            $image = $v['image1'];
        }
        if ($imgt == 2) {
            $quary = "update advert set image2 =? WHERE `Id`= ?";
            $image = $v['image2'];
        }
        if ($imgt == 3) {
            $quary = "update advert set image3 =? WHERE `Id`= ?";
            $image = $v['image2'];
        }
        if ($imgt == 4) {
            $quary = "update advert set image4 =? WHERE `Id`= ?";
            $image = $v['image4'];
        }
        $del_imgurl = "../" . $p_imgp . $image;
        $stmt = $dbh->prepare($quary);
        $done = $stmt->execute(array($img, $vid_d));
        $del_thumb = "../" . "images/vthumbs/" . $image;
        if ($done) {
            if ($image != "na.jpg") {
                unlink($del_imgurl);
                if ($imgt == 1) {
                    unlink($del_thumb);
                }
            }
            echo CommonBase::jsAlert("Image Changed.");
            echo CommonBase::gotopage(CommonBase::full_SiteUrl());
        }
    }
}







if (isset($_GET['carsale_search'])) {

    if (!is_numeric(CommonBase::decrypt($carsale))) {
        echo CommonBase::jsAlert("Invalid Entry !");
    } else {

        $q = " select a.* from advert a WHERE a.status = 1 AND a.fk_carsales = ? ";
        $value = array();
        array_push($value, CommonBase::decrypt($carsale));
        if ($Stock != null) {
            $q .= "AND a.fk_stock = ? ";
            array_push($value, CommonBase::decrypt($Stock));
        }
        if ($Category != null) {
            $q .= "AND a.fk_type = ?";
            array_push($value, CommonBase::decrypt($Category));
        }
        if ($Make != null) {
            $q .= "AND a.fk_make = ?";
            array_push($value, CommonBase::decrypt($Make));
        }
        if ($Model != null) {
            $q .= "AND a.fk_model = ?";
            array_push($value, CommonBase::decrypt($Model));
        }
        if ($BodyType != null) {
            $q .= "AND a.fk_body_type = ?";
            array_push($value, CommonBase::decrypt($BodyType));
        }
        if ($Transmission != null) {
            $q .= "AND a.fk_transmission = ?";
            array_push($value, CommonBase::decrypt($Transmission));
        }
        if ($FuelType != null) {
            $q .= "AND a.fk_fuel = ?";
            array_push($value, CommonBase::decrypt($FuelType));
        }
        if ($BaseColur != null) {
            $q .= "AND a.fk_color = ?";
            array_push($value, CommonBase::decrypt($BaseColur));
        }
        if ($ys != null && $ye != null) {
            $q .= "AND  a.yearmonth BEtWEEN ? AND ?+1 ";
            array_push($value, $ys);
            array_push($value, $ye);
        }
        if ($key != null) {
            $q .= "AND (a.`search` LIKE ? OR a.`Id` = ? OR a.modeltxt LIKE ? )";
            array_push($value, "%$key%");
            array_push($value, "%$key%");
            array_push($value, "%$key%");
        }
        if ($chasi != null) {
            $chasi = str_replace("*", "%", $chasi);
            $q .= "AND  a.chasi LIKE ?  ";
            array_push($value, $chasi);
            $chasi = str_replace("%", "*", $chasi);
        }
        if ($id != null) {
            $q .= "AND a.ref =? ";
            array_push($value, $id);
        }

        if ($std != null && $ed != null) {
            $s_date = date("Y-m-d", strtotime($std));
            $e_date = date("Y-m-d", strtotime($ed));
            if ($s_date < $e_date || $s_date == $e_date) {
                $q .= "And addt BETWEEN ? AND ?";
                array_push($value, $s_date);
                array_push($value, $e_date);
            } else {
                //echo CommonBase::jsAlert("invalid Date Range");
                // exit();
            }
        }

        $q .= " ORDER BY Id desc";
        $myCon = new ControlPadDB;
        $dbh = $myCon->dbh;

        $stmt_search = $dbh->prepare($q);
        $stmt_search->execute($value);
    }
}





if (isset($_POST['addins2'])) {
    //
    $upload = new http_upload('en');
    $file = $upload->getFiles();

    $myCon = new ControlPadDB;
    $dbh = $myCon->dbh;
    $count = FALSE;
    foreach ($file as $currentFile) {
        //var_dump($currentFile->size);
        if (!$currentFile->isValid()) {
            $count = true;
        }
    }

    if ($count) {
        $errmsg = "NO File Selected ! ";
    } else {

        foreach ($file as $currentFile) {
            $t = array("jpg", "png", "gif", "webp");
            //$currentFile->_chmod
            $currentFile->setValidExtensions($t, $mode = 'accept');
            if (PEAR::isError($currentFile)) {
                //error of file
            } elseif ($currentFile->isValid()) {
                $currentFile->setName('real');
                //   $final_dir = $this->getDir($posision_cr);

                $dest_dir = 'admincontent/insp/';
                if (@!is_dir($dest_dir)) {
                    mkdir($dest_dir);
                }
                $dest_name = $currentFile->moveTo($dest_dir);
                if (PEAR::isError($dest_name)) {
                    //  $this->setError($dest_name->getMessage());
                    error_log('File upload error: ' . $dest_name->getMessage());
                } else {
                    $realname = $currentFile->getProp('real');
                    $vid = $myCon->escapeString(CommonBase::decrypt($vid));

                    $stmt = $dbh->prepare("Update vehicle SET ins2 = ? WHERE Id = ?");
                    $imgfullPath = $dest_dir . $dest_name;
                    $done = $stmt->execute(array($imgfullPath, $vid));
                    // $stmt->execute();
                    if ($done) {
                        $addedIdTemp = CommonBase::encrypt($dbh->lastInsertId());
                        $addedId = $addedIdTemp;
                        echo CommonBase::jsAlert("IMG Added Sucssefully ,this window will automaticaly close.");
                        echo "<script type=\"text/javascript\" >opener.location=('searchVehicles.php?&search=$search&searchtext=$searchtext')</script>";
                        echo "<script type=\"text/javascript\" >self.close()</script>";
                    }
                }
            } else {
                //nofile
            }
        }
    }
}


if (isset($_POST['vSearch'])) {
    $searchBy = "Id";
    if ($searchtext == NULL) {
        $errmsg = "Invalid Keyword";
    } else {
        $searchtext = str_replace("*", "%", $searchtext);
        if ($search == 1) {
            $searchBy = "regNo";
        } elseif ($search == 2) {
            $searchBy = "fk_seller";
        } elseif ($search == 3) {
            $searchBy = "fk_buyer";
        }
        $myCon = new ControlPadDB;
        $dbh = $myCon->dbh;
        $stmt = $dbh->prepare("SELECT * FROM vehicle WHERE $searchBy LIKE ? and status != 0");
        $stmt->execute(array($searchtext));
    }
}
?>
